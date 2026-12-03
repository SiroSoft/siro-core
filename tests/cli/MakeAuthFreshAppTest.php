<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Cli;

use PHPUnit\Framework\TestCase;
use Siro\Core\Cache;
use Siro\Core\Console;
use Siro\Core\Database;
use Siro\Core\Env;
use Siro\Core\Logger;
use Siro\Core\Queue;

/**
 * Regression tests for CLI full-test F2 + F3 (audit #2):
 *
 * F2 — `make:auth` on a fresh app generated only an
 * `add_auth_fields_to_users_table` migration, so `migrate` failed with
 * `no such table: users` and the jobs migration was never reached.
 * F3 — `make:auth` overwrote `routes/api.php` wholesale (a pre-existing
 * `/api/health` route was deleted) and re-running it duplicated the auth
 * migrations with new timestamps.
 */
final class MakeAuthFreshAppTest extends TestCase
{
    private Console $console;
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/siro_auth_test_' . bin2hex(random_bytes(4));
        foreach (
            [
                'app/Controllers', 'app/Models', 'app/Services',
                'database/migrations', 'database/seeds', 'config',
                'storage/framework', 'storage/logs', 'storage/cache',
                'routes', 'public',
            ] as $dir
        ) {
            mkdir($this->tempDir . '/' . $dir, 0777, true);
        }

        file_put_contents(
            $this->tempDir . '/.env',
            "APP_ENV=testing\nAPP_DEBUG=true\nAPP_KEY=testing_app_key_for_hmac_32chars!!\n"
            . "DB_CONNECTION=sqlite\nDB_DATABASE=:memory:\n"
            . "JWT_SECRET=this_is_a_sufficiently_long_jwt_secret_for_tests_1234\n"
        );
        file_put_contents(
            $this->tempDir . '/config/database.php',
            '<?php return ["driver" => "sqlite", "database" => ":memory:", "charset" => "utf8mb4", '
            . '"slow_query_threshold" => 500];'
        );
        // Pre-existing routes file, as a fresh scaffold has it: a custom
        // /api/health route that make:auth must NOT delete (F3).
        file_put_contents(
            $this->tempDir . '/routes/api.php',
            "<?php\n\ndeclare(strict_types=1);\n\n"
            . "\$app->router->get('/api/health', function () { return ['success' => true]; });\n"
        );
        file_put_contents($this->tempDir . '/routes/schedule.php', "<?php\n\ndeclare(strict_types=1);\n");

        Env::reset();
        Database::purgeAll();
        Cache::reset();
        Logger::reset();

        $this->console = new Console($this->tempDir);
    }

    protected function tearDown(): void
    {
        Env::reset();
        Database::purgeAll();
        Cache::reset();
        Logger::reset();
        $this->rrmdir($this->tempDir);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $item) {
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function runSilent(array $argv): int
    {
        ob_start();
        try {
            return $this->console->run($argv);
        } finally {
            ob_end_clean();
        }
    }

    /** @return array<int, string> */
    private function migrationNames(): array
    {
        $files = glob($this->tempDir . '/database/migrations/*.php') ?: [];
        return array_map('basename', $files);
    }

    private function countMigrations(string $suffix): int
    {
        $count = 0;
        foreach ($this->migrationNames() as $name) {
            if (str_ends_with($name, '_' . $suffix . '.php')) {
                $count++;
            }
        }

        return $count;
    }

    private function tableExists(string $table): bool
    {
        $stmt = Database::connection()->prepare(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = :table"
        );
        $stmt->execute([':table' => $table]);

        return (int) $stmt->fetchColumn() > 0;
    }

    /** @return array<int, string> */
    private function tableColumns(string $table): array
    {
        $stmt = Database::connection()->query("PRAGMA table_info({$table})");
        $columns = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $columns[] = (string) $row['name'];
        }

        return $columns;
    }

    public function testFreshAppMakeAuthThenMigrateSucceedsAndQueueWorks(): void
    {
        $this->assertSame(0, $this->runSilent(['siro', 'make:auth']));

        $names = $this->migrationNames();
        $this->assertCount(4, $names, 'Expected 4 auth migrations: ' . implode(', ', $names));
        $this->assertSame(1, $this->countMigrations('create_users_table'));
        $this->assertSame(1, $this->countMigrations('create_refresh_tokens_table'));
        $this->assertSame(1, $this->countMigrations('add_auth_fields_to_users_table'));
        $this->assertSame(1, $this->countMigrations('create_jobs_table'));

        // create_users must sort before add_auth_fields (migrate is filename order).
        $sorted = $names;
        sort($sorted);
        $createPos = array_search($this->findMigration('create_users_table'), $sorted, true);
        $addPos = array_search($this->findMigration('add_auth_fields_to_users_table'), $sorted, true);
        $this->assertNotFalse($createPos);
        $this->assertNotFalse($addPos);
        $this->assertLessThan($addPos, $createPos, 'create_users must run before add_auth_fields');

        $this->assertSame(0, $this->runSilent(['siro', 'migrate']), 'migrate must succeed on a fresh app');
        $this->assertTrue($this->tableExists('users'), 'users table must exist after migrate');
        $this->assertTrue($this->tableExists('refresh_tokens'), 'refresh_tokens table must exist after migrate');
        $this->assertTrue($this->tableExists('jobs'), 'jobs table must exist after migrate');
        $this->assertTrue($this->tableExists('failed_jobs'), 'failed_jobs table must exist after migrate');

        $userColumns = $this->tableColumns('users');
        foreach (
            ['id', 'name', 'email', 'password', 'status', 'role', 'token_version', 'login_attempts',
                'locked_until', 'email_verified_at', 'verification_token',
                'password_reset_token', 'password_reset_expires_at', 'created_at', 'updated_at'] as $column
        ) {
            $this->assertContains($column, $userColumns, "users table is missing column {$column}");
        }

        // The queue must be usable after make:auth on a fresh app (F2 knock-on).
        Queue::push('App\\Jobs\\ProbeJob', ['probe' => true]);
        $count = (int) Database::connection()->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
        $this->assertSame(1, $count, 'Queue::push() must insert one job row');
    }

    public function testMakeAuthPreservesExistingRoutes(): void
    {
        $this->assertSame(0, $this->runSilent(['siro', 'make:auth']));

        $routes = (string) file_get_contents($this->tempDir . '/routes/api.php');
        $this->assertStringContainsString('/api/health', $routes, 'Pre-existing /api/health route must survive');
        $this->assertStringContainsString('AuthController', $routes, 'Auth routes must be added');
        $this->assertStringContainsString('/auth/login', $routes);
        $this->assertStringContainsString('/auth/register', $routes);
        $this->assertStringContainsString('/auth/me', $routes);

        // The merged file must still be valid PHP.
        $lint = [];
        $lintExit = 0;
        exec(PHP_BINARY . ' -l ' . escapeshellarg($this->tempDir . '/routes/api.php') . ' 2>&1', $lint, $lintExit);
        $this->assertSame(0, $lintExit, implode("\n", $lint));
    }

    public function testRerunningMakeAuthDoesNotDuplicateMigrationsOrClobberRoutes(): void
    {
        $this->assertSame(0, $this->runSilent(['siro', 'make:auth']));
        $routesAfterFirst = (string) file_get_contents($this->tempDir . '/routes/api.php');

        // Second run: AuthController exists, so the controller prompt is
        // declined on empty stdin and routes are skipped as already present.
        $this->assertSame(0, $this->runSilent(['siro', 'make:auth']));

        $this->assertSame(1, $this->countMigrations('create_users_table'));
        $this->assertSame(1, $this->countMigrations('create_refresh_tokens_table'));
        $this->assertSame(1, $this->countMigrations('add_auth_fields_to_users_table'));
        $this->assertSame(1, $this->countMigrations('create_jobs_table'));
        $this->assertCount(4, $this->migrationNames(), 'Re-run must not add migrations');

        $routesAfterSecond = (string) file_get_contents($this->tempDir . '/routes/api.php');
        $this->assertSame($routesAfterFirst, $routesAfterSecond, 'Re-run must not touch routes/api.php');
        $this->assertSame(1, substr_count($routesAfterSecond, '/auth/login'), 'Auth routes must appear once');
        $this->assertStringContainsString('/api/health', $routesAfterSecond);
    }

    public function testMakeAuthSkipsCreateUsersWhenOneAlreadyExists(): void
    {
        // An app that already ran `make:migration create_users_table`
        // (Y_m_d_His filenames): make:auth must not add a second one, and
        // its add_auth_fields migration must still sort after it.
        $this->assertSame(0, $this->runSilent(['siro', 'make:migration', 'create_users_table']));
        $this->assertSame(1, $this->countMigrations('create_users_table'));

        $this->assertSame(0, $this->runSilent(['siro', 'make:auth']));
        $this->assertSame(1, $this->countMigrations('create_users_table'), 'No duplicate create_users migration');
        $this->assertSame(1, $this->countMigrations('add_auth_fields_to_users_table'));

        $sorted = $this->migrationNames();
        sort($sorted);
        $createPos = array_search($this->findMigration('create_users_table'), $sorted, true);
        $addPos = array_search($this->findMigration('add_auth_fields_to_users_table'), $sorted, true);
        $this->assertNotFalse($createPos);
        $this->assertNotFalse($addPos);
        $this->assertLessThan($addPos, $createPos, 'add_auth_fields must run after the existing create_users');

        $this->assertSame(
            0,
            $this->runSilent(['siro', 'migrate']),
            'migrate must succeed with pre-existing users migration'
        );
        $this->assertTrue($this->tableExists('users'));
        $this->assertContains('email_verified_at', $this->tableColumns('users'));
    }

    public function testRerunningMakeAuthWhenFullyInstalledSkipsImmediately(): void
    {
        // P0-3: on a project where auth is already fully installed (the
        // `siro new` template ships it), a re-run must print "already
        // exists, skipped", exit 0, touch nothing, and — critically —
        // never prompt on stdin (the old run hung ~78s waiting for an
        // invisible answer).
        $this->assertSame(0, $this->runSilent(['siro', 'make:auth']));
        $routesBefore = (string) file_get_contents($this->tempDir . '/routes/api.php');
        $this->assertCount(4, $this->migrationNames());

        ob_start();
        try {
            $exit = $this->console->run(['siro', 'make:auth']);
        } finally {
            $output = (string) ob_get_clean();
        }
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Auth already exists, skipped.', $output);
        $this->assertCount(4, $this->migrationNames(), 'second run must not add migrations');
        $this->assertSame(
            $routesBefore,
            (string) file_get_contents($this->tempDir . '/routes/api.php'),
            'second run must not touch routes/api.php'
        );
    }

    public function testMakeAuthUserModelFillableCoversServiceKeys(): void
    {
        // P0-1 family: every key UserService::createUser()/verifyEmail()/
        // resetPassword() sets must be in the generated User model's
        // $fillable, otherwise the fillable-discard warning becomes an
        // HTTP 500 on register/verify/reset. created_at must not be
        // passed explicitly (the model auto-manages $timestamps).
        $this->assertSame(0, $this->runSilent(['siro', 'make:auth']));
        $model = (string) file_get_contents($this->tempDir . '/app/Models/User.php');
        foreach (
            ['role', 'status', 'token_version', 'verification_token', 'email_verified_at',
                'password_reset_token', 'password_reset_expires_at', 'login_attempts', 'locked_until'] as $field
        ) {
            $this->assertStringContainsString("'{$field}'", $model, "User \$fillable must contain {$field}");
        }
        $service = (string) file_get_contents($this->tempDir . '/app/Services/UserService.php');
        $this->assertStringNotContainsString("'created_at' =>", $service);
        $this->assertStringContainsString("'role' =>", $service);
    }

    private function findMigration(string $suffix): string
    {
        foreach ($this->migrationNames() as $name) {
            if (str_ends_with($name, '_' . $suffix . '.php')) {
                return $name;
            }
        }

        $this->fail("No migration found with suffix {$suffix}");
    }
}
