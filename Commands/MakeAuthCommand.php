<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

/**
 * Generate complete auth system scaffolding.
 *
 * Creates migrations, AuthController, User model, UserService,
 * RefreshTokenService, and auth routes for register/login/me/
 * refresh/logout/verifyEmail/forgotPassword/resetPassword.
 *
 * @package Siro\Core\Commands
 */
final class MakeAuthCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport;

    public function __construct(private readonly string $basePath)
    {
    }

    /** @param array<int, string> $args */
    public function run(array $args): int
    {
        // P0-3: on a `siro new` project auth already exists (the template
        // ships it). Re-running make:auth used to prompt for overwrites
        // and hang on invisible stdin. Detect a complete install up front
        // and exit cleanly without reading stdin at all.
        if ($this->isAuthAlreadyInstalled()) {
            $this->write('Auth already exists, skipped.');
            $this->write('  AuthController, User model, services, migrations and routes are already present.');
            return 0;
        }

        $this->generateMigrations();
        $this->generateAuthController();
        $this->updateUserModel();
        $this->generateServices();
        $this->updateRoutes();

        $this->write('');
        $this->write('Auth system generated successfully!');
        $this->write('');
        $this->write('Next steps:');
        $this->write('  1. Run: php siro migrate');
        $this->write('  2. Run: php siro db:seed (optional, creates admin user)');
        $this->write('');

        return 0;
    }

    /**
     * True when a complete auth system is already installed: controller,
     * User model, both services, auth routes, and the three auth
     * migrations. A partial install still runs the normal generators
     * (per-file skips), so this only short-circuits the fully-done case.
     */
    private function isAuthAlreadyInstalled(): bool
    {
        foreach (
            [
                'app' . DIRECTORY_SEPARATOR . 'Controllers' . DIRECTORY_SEPARATOR . 'AuthController.php',
                'app' . DIRECTORY_SEPARATOR . 'Models' . DIRECTORY_SEPARATOR . 'User.php',
                'app' . DIRECTORY_SEPARATOR . 'Services' . DIRECTORY_SEPARATOR . 'UserService.php',
                'app' . DIRECTORY_SEPARATOR . 'Services' . DIRECTORY_SEPARATOR . 'RefreshTokenService.php',
            ] as $relative
        ) {
            if (!is_file($this->basePath . DIRECTORY_SEPARATOR . $relative)) {
                return false;
            }
        }

        $routesPath = $this->basePath . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'api.php';
        if (!is_file($routesPath) || !str_contains((string) file_get_contents($routesPath), 'AuthController')) {
            return false;
        }

        $migrationDir = $this->basePath . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
        if (!is_dir($migrationDir)) {
            return false;
        }
        $files = $this->scanMigrationFiles($migrationDir);
        return $this->hasCreateUsersMigration($files)
            && $this->hasRefreshTokensMigration($files)
            && $this->hasAuthFieldsMigration($files);
    }

    private function generateMigrations(): void
    {
        $migrationDir = $this->basePath . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
        if (!is_dir($migrationDir)) {
            mkdir($migrationDir, 0775, true);
        }

        $files = $this->scanMigrationFiles($migrationDir);
        $taken = [];
        foreach ($files as $file) {
            $taken[$file['name']] = true;
        }
        // One base timestamp, strictly increasing offsets: create_users must
        // sort before add_auth_fields (migrate runs files in filename order).
        // If a create-users migration already exists, new files use ITS
        // timestamp format and start after ITS timestamp: make:migration
        // writes Y_m_d_His names, which sort after YmdHis names, so a plain
        // add_auth_fields file would otherwise run before it.
        [$format, $base] = $this->timestampPlan($this->existingCreateUsersFilename($files));
        $offset = 0;

        if (!$this->hasCreateUsersMigration($files)) {
            $filename = $this->nextMigrationFilename($taken, $base, $offset, 'create_users_table', $format);
            file_put_contents($migrationDir . DIRECTORY_SEPARATOR . $filename, $this->createUsersMigrationTemplate());
            $this->write('Generated: database/migrations/..._create_users_table.php');
        } else {
            $this->write('Exists: database/migrations/..._create_users_table.php (skipped)');
        }

        if (!$this->hasRefreshTokensMigration($files)) {
            $filename = $this->nextMigrationFilename($taken, $base, $offset, 'create_refresh_tokens_table', $format);
            file_put_contents($migrationDir . DIRECTORY_SEPARATOR . $filename, $this->refreshTokenMigrationTemplate());
            $this->write('Generated: database/migrations/..._create_refresh_tokens_table.php');
        } else {
            $this->write('Exists: database/migrations/..._create_refresh_tokens_table.php (skipped)');
        }

        if (!$this->hasAuthFieldsMigration($files)) {
            $filename = $this->nextMigrationFilename($taken, $base, $offset, 'add_auth_fields_to_users_table', $format);
            file_put_contents($migrationDir . DIRECTORY_SEPARATOR . $filename, $this->authFieldsMigrationTemplate());
            $this->write('Generated: database/migrations/..._add_auth_fields_to_users_table.php');
        } else {
            $this->write('Exists: database/migrations/..._add_auth_fields_to_users_table.php (skipped)');
        }

        if (!$this->hasJobsMigration($files)) {
            $filename = $this->nextMigrationFilename($taken, $base, $offset, 'create_jobs_table', $format);
            file_put_contents($migrationDir . DIRECTORY_SEPARATOR . $filename, $this->jobsMigrationTemplate());
            $this->write('Generated: database/migrations/..._create_jobs_table.php');
        } else {
            $this->write('Exists: database/migrations/..._create_jobs_table.php (skipped)');
        }
    }

    /** @return array<int, array{name: string, content: string}> */
    private function scanMigrationFiles(string $migrationDir): array
    {
        $files = [];
        foreach (glob($migrationDir . DIRECTORY_SEPARATOR . '*.php') ?: [] as $path) {
            $content = file_get_contents($path);
            $files[] = ['name' => basename($path), 'content' => is_string($content) ? $content : ''];
        }

        return $files;
    }

    /**
     * Next unused timestamped migration filename. Offsets strictly increase
     * so files generated in one run sort in generation order.
     *
     * @param array<string, bool> $taken Basenames already present or generated.
     */
    private function nextMigrationFilename(
        array &$taken,
        int $base,
        int &$offset,
        string $suffix,
        string $format
    ): string {
        do {
            $filename = date($format, $base + $offset) . '_' . $suffix . '.php';
            $offset++;
        } while (isset($taken[$filename]));
        $taken[$filename] = true;

        return $filename;
    }

    /** @param array<int, array{name: string, content: string}> $files */
    private function existingCreateUsersFilename(array $files): ?string
    {
        foreach ($files as $file) {
            if (str_ends_with($file['name'], '_create_users_table.php')) {
                return $file['name'];
            }
            if (str_contains($file['content'], "Schema::create('users'")) {
                return $file['name'];
            }
        }

        return null;
    }

    /**
     * Timestamp format + base epoch for this run's migrations.
     *
     * @return array{0: string, 1: int} [date() format, base epoch]
     */
    private function timestampPlan(?string $createUsersName): array
    {
        $base = time();
        $format = 'YmdHis';
        if ($createUsersName === null) {
            return [$format, $base];
        }

        $epoch = false;
        if (preg_match('/^(\d{4})_(\d{2})_(\d{2})_(\d{2})(\d{2})(\d{2})_/', $createUsersName, $m) === 1) {
            $format = 'Y_m_d_His';
            $epoch = strtotime("{$m[1]}-{$m[2]}-{$m[3]} {$m[4]}:{$m[5]}:{$m[6]}");
        } elseif (preg_match('/^(\d{14})_/', $createUsersName, $m) === 1) {
            $parsed = \DateTimeImmutable::createFromFormat('YmdHis', $m[1]);
            $epoch = $parsed === false ? false : $parsed->getTimestamp();
        }

        if ($epoch !== false) {
            $base = max($base, $epoch + 1);
        }

        return [$format, $base];
    }

    /** @param array<int, array{name: string, content: string}> $files */
    private function hasCreateUsersMigration(array $files): bool
    {
        foreach ($files as $file) {
            if (str_ends_with($file['name'], '_create_users_table.php')) {
                return true;
            }
            if (str_contains($file['content'], "Schema::create('users'")) {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, array{name: string, content: string}> $files */
    private function hasRefreshTokensMigration(array $files): bool
    {
        foreach ($files as $file) {
            if (str_ends_with($file['name'], '_create_refresh_tokens_table.php')) {
                return true;
            }
            if (str_contains($file['content'], "Schema::create('refresh_tokens'")) {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, array{name: string, content: string}> $files */
    private function hasAuthFieldsMigration(array $files): bool
    {
        foreach ($files as $file) {
            if (str_ends_with($file['name'], '_add_auth_fields_to_users_table.php')) {
                return true;
            }
            if (
                str_contains($file['content'], "Schema::table('users'")
                && str_contains($file['content'], 'verification_token')
            ) {
                return true;
            }
        }

        return false;
    }

    /** @param array<int, array{name: string, content: string}> $files */
    private function hasJobsMigration(array $files): bool
    {
        foreach ($files as $file) {
            if (str_ends_with($file['name'], '_create_jobs_table.php')) {
                return true;
            }
            if (str_contains($file['content'], "Schema::create('jobs'")) {
                return true;
            }
            if (str_contains($file['content'], 'CREATE TABLE IF NOT EXISTS jobs')) {
                return true;
            }
        }

        return false;
    }

    private function generateAuthController(): void
    {
        $controllerDir = $this->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Controllers';
        if (!is_dir($controllerDir)) {
            mkdir($controllerDir, 0775, true);
        }

        $path = $controllerDir . DIRECTORY_SEPARATOR . 'AuthController.php';
        if (is_file($path)) {
            if (!$this->confirmOverwrite($this->basePath, $path)) {
                $this->write('Skipped: app/Controllers/AuthController.php');
                return;
            }
        }

        file_put_contents($path, $this->controllerTemplate());
        $this->write('Generated: app/Controllers/AuthController.php');
    }

    private function updateUserModel(): void
    {
        $path = $this
            ->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Models' . DIRECTORY_SEPARATOR .
            'User.php';
        if (is_file($path)) {
            $this->write('Exists: app/Models/User.php (skipped)');
            return;
        }

        $modelDir = dirname($path);
        if (!is_dir($modelDir)) {
            mkdir($modelDir, 0775, true);
        }

        file_put_contents($path, $this->modelTemplate());
        $this->write('Generated: app/Models/User.php');
    }

    private function generateServices(): void
    {
        $serviceDir = $this->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Services';
        if (!is_dir($serviceDir)) {
            mkdir($serviceDir, 0775, true);
        }

        $userServicePath = $serviceDir . DIRECTORY_SEPARATOR . 'UserService.php';
        if (!is_file($userServicePath)) {
            file_put_contents($userServicePath, $this->userServiceTemplate());
            $this->write('Generated: app/Services/UserService.php');
        } else {
            $this->write('Exists: app/Services/UserService.php (skipped)');
        }

        $refreshPath = $serviceDir . DIRECTORY_SEPARATOR . 'RefreshTokenService.php';
        if (!is_file($refreshPath)) {
            file_put_contents($refreshPath, $this->refreshTokenServiceTemplate());
            $this->write('Generated: app/Services/RefreshTokenService.php');
        } else {
            $this->write('Exists: app/Services/RefreshTokenService.php (skipped)');
        }
    }

    private function updateRoutes(): void
    {
        $path = $this->basePath . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'api.php';
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        if (!is_file($path)) {
            file_put_contents($path, $this->routesTemplate());
            $this->write('Updated: routes/api.php');
            return;
        }

        $existing = (string) file_get_contents($path);
        if (str_contains($existing, 'AuthController')) {
            $this->write('Exists: routes/api.php (already has auth routes)');
            return;
        }

        // Merge: never overwrite existing routes. Keep the file as-is, add any
        // missing imports, and append the auth group at the end.
        $routerExpr = str_contains($existing, '$app->router')
            ? '$app->router'
            : (str_contains($existing, '$router->') ? '$router' : '$app->router');

        $merged = $existing;
        foreach (
            [
                'App\\Controllers\\AuthController',
                'Siro\\Core\\Middleware\\CorsMiddleware',
                'Siro\\Core\\Middleware\\JsonMiddleware',
            ] as $fqcn
        ) {
            if (!str_contains($merged, $fqcn)) {
                $merged = $this->insertUseStatement($merged, $fqcn);
            }
        }

        $merged = rtrim($merged) . "\n\n" . $this->authRoutesBlock($routerExpr) . "\n";
        file_put_contents($path, $merged);
        $this->write('Updated: routes/api.php (auth routes added, existing routes preserved)');
    }

    /**
     * Insert a `use` statement after the declare line (or after `<?php` when
     * there is none). Routes files have no namespace, so placement among the
     * other imports does not matter.
     */
    private function insertUseStatement(string $content, string $fqcn): string
    {
        $use = 'use ' . $fqcn . ';';
        $lines = explode("\n", $content);
        $insertAt = 0;
        foreach ($lines as $i => $line) {
            $trimmed = trim($line);
            if (str_starts_with($trimmed, 'declare(')) {
                $insertAt = $i + 1;
                break;
            }
            if (str_starts_with($trimmed, '<?php')) {
                $insertAt = $i + 1;
            }
        }
        array_splice($lines, $insertAt, 0, [$use]);

        return implode("\n", $lines);
    }

    /**
     * The auth `/api` group from the full template, as a standalone block
     * that can be appended to an existing routes file.
     */
    private function authRoutesBlock(string $routerExpr): string
    {
        $block = <<<'PHP'
__ROUTER__->group('/api', [CorsMiddleware::class], function (\Siro\Core\Router $router): void {
    $router->post('/auth/register', [AuthController::class, 'register'])
        ->middleware([JsonMiddleware::class, 'throttle:30,1']);

    $router->post('/auth/login', [AuthController::class, 'login'])
        ->middleware([JsonMiddleware::class, 'throttle:60,1']);

    $router->post('/auth/refresh', [AuthController::class, 'refresh'])
        ->middleware([JsonMiddleware::class, 'throttle:30,1']);

    $router->post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware([JsonMiddleware::class, 'throttle:10,1']);

    $router->post('/auth/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware([JsonMiddleware::class, 'throttle:10,1']);

    $router->post('/auth/verify-email', [AuthController::class, 'verifyEmail'])
        ->middleware([JsonMiddleware::class, 'throttle:10,1']);

    $router->get('/auth/me', [AuthController::class, 'me'])
        ->middleware(['auth', 'throttle:120,1']);

    $router->post('/auth/logout', [AuthController::class, 'logout'])
        ->middleware(['auth', 'throttle:60,1']);
});
PHP;

        return str_replace('__ROUTER__', $routerExpr, $block);
    }

    private function controllerTemplate(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\User;
use App\Services\RefreshTokenService;
use App\Services\UserService;
use Siro\Core\Request;
use Siro\Core\Response;
use Throwable;

final class AuthController
{
    public function __construct(
        private readonly UserService $userService,
        private readonly RefreshTokenService $refreshTokenService,
    ) {
    }

    public function register(Request $request): Response
    {
        $request->validate([
            'name' => 'required|min:3|max:120',
            'email' => 'required|email|max:255',
            'password' => 'required|min:8|max:255',
        ]);

        $email = strtolower(trim($request->string('email')));

        $existingUser = $this->userService->getByEmail($email);
        if ($existingUser !== null) {
            return Response::error('Validation failed', 422, [
                'email' => ['Email has already been taken'],
            ]);
        }

        try {
            $user = $this->userService->createUser([
                'name' => $request->string('name'),
                'email' => $email,
                'password' => $request->string('password'),
            ]);
        } catch (Throwable) {
            return Response::error('Unable to create account', 500);
        }

        $userId = (int) $user->id;
        $tokens = $this->tokenPair($userId);

        return Response::created([
            'token' => $tokens['token'],
            'refresh_token' => $tokens['refresh_token'],
            'token_type' => 'Bearer',
            'expires_in' => $tokens['ttl'],
            'user' => [
                'id' => $userId,
                'name' => $request->string('name'),
                'email' => $email,
            ],
        ], 'Register successful');
    }

    public function login(Request $request): Response
    {
        $request->validate([
            'email' => 'required|email|max:255',
            'password' => 'required|min:8|max:255',
        ]);

        $email = strtolower(trim($request->string('email')));
        $userData = $this->userService->getByEmail($email);

        if ($userData === null || !isset($userData['password']) || !is_string($userData['password'])) {
            return Response::error('Invalid credentials', 401);
        }

        if ((int) ($userData['status'] ?? 0) !== 1) {
            return Response::error('Account is inactive', 403);
        }

        $lockedUntil = $userData['locked_until'] ?? null;
        if ($lockedUntil !== null && $lockedUntil !== '' && strtotime($lockedUntil) > time()) {
            return Response::error('Account is temporarily locked. Try again later.', 429);
        }

        if (!password_verify($request->string('password'), $userData['password'])) {
            $rawId = $userData['id'] ?? 0;
            $rawAttempts = $userData['login_attempts'] ?? 0;
            $this->userService->incrementLoginAttempts((int) $rawId, (int) $rawAttempts);
            return Response::error('Invalid credentials', 401);
        }

        $rawId = $userData['id'] ?? 0;
        $this->userService->resetLoginAttempts((int) $rawId);

        $tokens = $this->tokenPair((int) $rawId);
        $name = (string) ($userData['name'] ?? '');
        $emailField = (string) ($userData['email'] ?? '');

        return Response::success([
            'token' => $tokens['token'],
            'refresh_token' => $tokens['refresh_token'],
            'token_type' => 'Bearer',
            'expires_in' => $tokens['ttl'],
            'user' => [
                'id' => (int) $rawId,
                'name' => $name,
                'email' => $emailField,
            ],
        ], 'Login successful');
    }

    public function refresh(Request $request): Response
    {
        $request->validate(['refresh_token' => 'required']);

        $tokens = $this->refreshTokenService->verifyAndRotate($request->string('refresh_token'));

        if ($tokens === null) {
            return Response::error('Invalid or expired refresh token', 401);
        }

        return Response::success([
            'token' => $tokens['token'],
            'refresh_token' => $tokens['refresh_token'],
            'token_type' => 'Bearer',
            'expires_in' => $tokens['ttl'],
        ], 'Token refreshed');
    }

    public function me(Request $request): Response
    {
        $user = $request->user();
        if ($user === null) {
            return Response::error('Unauthorized', 401);
        }

        unset($user['claims']);
        return Response::success($user, 'Authenticated user');
    }

    public function logout(Request $request): Response
    {
        $user = $request->user();
        $rawId = $user['id'] ?? 0;
        $userId = (int) $rawId;

        if ($userId <= 0) {
            return Response::error('Unauthorized', 401);
        }

        if (!$this->userService->incrementTokenVersion($userId)) {
            return Response::error('Unable to revoke token', 500);
        }
        // F2: bumping token_version alone does not kill refresh tokens —
        // verifyAndRotate would mint a fresh pair at the new version.
        $this->refreshTokenService->revokeAllForUser($userId);

        return Response::success(null, 'Logout successful. Token revoked.');
    }

    public function verifyEmail(Request $request): Response
    {
        $request->validate(['token' => 'required']);

        $token = $request->string('token');
        $result = $this->userService->verifyEmail($token);

        if (!$result) {
            return Response::error('Invalid verification token', 400);
        }

        return Response::success(null, 'Email verified successfully');
    }

    public function forgotPassword(Request $request): Response
    {
        $request->validate(['email' => 'required|email']);

        $email = strtolower(trim($request->string('email')));
        $this->userService->initiatePasswordReset($email);

        return Response::success(null, 'If the email exists, a reset link has been sent.');
    }

    public function resetPassword(Request $request): Response
    {
        $request->validate([
            'token' => 'required',
            'password' => 'required|min:8|max:255',
        ]);

        $token = $request->string('token');
        $result = $this->userService->resetPassword($token, $request->string('password'));

        if (!$result) {
            return Response::error('Invalid or expired reset token', 400);
        }

        return Response::success(null, 'Password reset successfully');
    }

    /** @return array{token:string,refresh_token:string,ttl:int} */
    private function tokenPair(int $userId): array
    {
        return $this->refreshTokenService->createPair($userId);
    }
}
PHP;
    }

    private function modelTemplate(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Models;

use Siro\Core\Model;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $password
 * @property int $status
 * @property int $token_version
 * @property int $login_attempts
 * @property string|null $locked_until
 * @property string|null $email_verified_at
 * @property string|null $verification_token
 * @property string|null $password_reset_token
 * @property string|null $password_reset_expires_at
 * @property string $created_at
 * @property string|null $updated_at
 */
final class User extends Model
{
    protected string $table = 'users';

    /** @var array<int, string> */
    protected array $hidden = ['password'];

    /** @var array<string, string> */
    protected array $casts = [
        'id' => 'int',
        'status' => 'int',
        'token_version' => 'int',
        'login_attempts' => 'int',
        'locked_until' => 'datetime',
        'email_verified_at' => 'datetime',
    ];

    /** @var array<int, string> */
    protected array $fillable = [
        'name',
        'email',
        'password',
        'role',
        'status',
        // System-managed auth fields (server-side only — never accept these
        // from request input; UserService passes them explicitly). Every
        // key UserService::createUser()/verifyEmail()/resetPassword() sets
        // must be listed here, otherwise the fillable-discard warning
        // becomes an HTTP 500 (see MakeCrudCommand P0-1).
        'verification_token',
        'email_verified_at',
        'password_reset_token',
        'password_reset_expires_at',
        'token_version',
        'login_attempts',
        'locked_until',
    ];
}
PHP;
    }

    private function userServiceTemplate(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Siro\Core\DB;

final class UserService
{
    public function incrementTokenVersion(int $userId): bool
    {
        if ($userId <= 0) {
            return false;
        }

        $user = User::find($userId);
        if ($user === null) {
            return false;
        }

        $rawVersion = $user->token_version ?? 0;
        $currentVersion = is_numeric($rawVersion) ? (int) $rawVersion : 0;
        return $user->update(['token_version' => $currentVersion + 1]) > 0;
    }

    public function getTokenVersion(int $userId): int
    {
        $user = User::find($userId);
        if ($user === null) return 1;

        $rawVersion = $user->token_version ?? 0;
        return is_numeric($rawVersion) && (int) $rawVersion > 0 ? (int) $rawVersion : 1;
    }

    /** @return array<string, mixed>|null */
    public function getByEmail(string $email): ?array
    {
        $rows = User::where('email', '=', $email)->limit(1)->get();
        return $rows[0] ?? null;
    }

    /** @param array<string, mixed> $data */
    public function createUser(array $data): User
    {
        $passwordHash = password_hash((string) ($data['password'] ?? ''), PASSWORD_BCRYPT, ['cost' => 12]);
        if ($passwordHash === false) {
            throw new \RuntimeException('Password hashing failed');
        }

        // The first registered user is an admin (mirrors the template's
        // UserService); later users are plain users. The users table is
        // guaranteed to exist here: createUser only runs after migrate.
        // No created_at: the model auto-manages $timestamps (P0-1 family).
        $isFirstUser = DB::table('users')->count() === 0;

        $user = User::create([
            'name' => $data['name'] ?? '',
            'email' => strtolower(trim((string) ($data['email'] ?? ''))),
            'password' => $passwordHash,
            'status' => 1,
            'role' => $isFirstUser ? 'admin' : 'user',
            'token_version' => 1,
            'verification_token' => hash('sha256', bin2hex(random_bytes(32))),
        ]);

        return $user;
    }

    public function verifyEmail(string $token): bool
    {
        $hashedToken = hash('sha256', $token);
        $rows = User::where('verification_token', '=', $hashedToken)->limit(1)->get();
        $user = isset($rows[0]) ? User::hydrate($rows[0]) : null;

        if ($user === null) {
            return false;
        }

        $user->update([
            'email_verified_at' => date('Y-m-d H:i:s'),
            'verification_token' => null,
        ]);

        return true;
    }

    public function initiatePasswordReset(string $email): void
    {
        $rows = User::where('email', '=', $email)->limit(1)->get();
        $user = isset($rows[0]) ? User::hydrate($rows[0]) : null;

        if ($user === null) {
            return;
        }

        $resetToken = bin2hex(random_bytes(32));
        $hashedToken = hash('sha256', $resetToken);
        $user->update([
            'password_reset_token' => $hashedToken,
            'password_reset_expires_at' => date('Y-m-d H:i:s', time() + 3600),
        ]);
    }

    public function resetPassword(string $token, string $newPassword): bool
    {
        $hashedToken = hash('sha256', $token);
        $rows = User::where('password_reset_token', '=', $hashedToken)->limit(1)->get();
        $user = isset($rows[0]) ? User::hydrate($rows[0]) : null;

        if ($user === null) {
            return false;
        }

        $userData = $user->toArray();
        $expiresAt = (string) ($userData['password_reset_expires_at'] ?? '');

        if ($expiresAt !== '' && strtotime($expiresAt) < time()) {
            return false;
        }

        $passwordHash = password_hash($newPassword, PASSWORD_BCRYPT, ['cost' => 12]);
        if ($passwordHash === false) {
            return false;
        }

        $rawVersion = $userData['token_version'] ?? 1;
        $currentVersion = is_numeric($rawVersion) ? (int) $rawVersion : 1;

        $user->update([
            'password' => $passwordHash,
            'password_reset_token' => null,
            'password_reset_expires_at' => null,
            'token_version' => $currentVersion + 1,
        ]);

        // F2: revoke every outstanding refresh token on password reset.
        $rawId = $userData['id'] ?? 0;
        if (is_numeric($rawId) && (int) $rawId > 0) {
            DB::table('refresh_tokens')
                ->where('user_id', '=', (int) $rawId)
                ->update(['revoked' => 1]);
        }

        return true;
    }

    public function incrementLoginAttempts(int $userId, int $currentAttempts): void
    {
        $newAttempts = $currentAttempts + 1;
        $update = ['login_attempts' => $newAttempts];

        if ($newAttempts >= 5) {
            $update['locked_until'] = date('Y-m-d H:i:s', time() + 900);
        }

        DB::table('users')->where('id', '=', $userId)->update($update);
    }

    public function resetLoginAttempts(int $userId): void
    {
        DB::table('users')->where('id', '=', $userId)->update([
            'login_attempts' => 0,
            'locked_until' => null,
        ]);
    }
}
PHP;
    }

    private function refreshTokenServiceTemplate(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Services;

use Siro\Core\Auth\JWT;
use Siro\Core\DB;
use Siro\Core\Env;

final class RefreshTokenService
{
    public function __construct(
        private readonly UserService $userService,
    ) {
    }

    /** @return array{token: string, refresh_token: string, ttl: int} */
    public function createPair(int $userId): array
    {
        $ttl = max(60, (int) Env::get('JWT_TTL', '3600'));
        $refreshTtl = max(3600, (int) Env::get('JWT_REFRESH_TTL', '604800'));

        $tokenVersion = $this->userService->getTokenVersion($userId);
        $token = JWT::encodeAccess($userId, $tokenVersion, $ttl);
        $jti = bin2hex(random_bytes(16));
        $refreshToken = JWT::encodeRefresh($userId, $tokenVersion, $refreshTtl, $jti);

        DB::table('refresh_tokens')->insert([
            'jti' => $jti,
            'user_id' => $userId,
            'revoked' => 0,
            'expires_at' => date('Y-m-d H:i:s', time() + $refreshTtl),
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        return [
            'token' => $token,
            'refresh_token' => $refreshToken,
            'ttl' => $ttl,
        ];
    }

    /** @return array{token: string, refresh_token: string, ttl: int}|null */
    public function verifyAndRotate(string $refreshToken): ?array
    {
        try {
            $claims = JWT::decode($refreshToken);
        } catch (\Throwable) {
            return null;
        }

        if (($claims['type'] ?? '') !== JWT::TYPE_REFRESH) return null;

        $rawUserId = $claims['sub'] ?? 0;
        $rawJti = $claims['jti'] ?? '';
        $userId = (int) $rawUserId;
        $jti = (string) $rawJti;

        if ($userId <= 0 || $jti === '') return null;

        $stored = DB::table('refresh_tokens')
            ->where('jti', '=', $jti)
            ->where('revoked', '=', 0)
            ->first();

        if ($stored === null) return null;

        // F2: a refresh token minted before logout/password-reset (older
        // token_version) must not rotate into a fresh pair.
        $rawVer = $claims['ver'] ?? 0;
        if (!is_numeric($rawVer) || (int) $rawVer !== $this->userService->getTokenVersion($userId)) {
            DB::table('refresh_tokens')
                ->where('jti', '=', $jti)
                ->update(['revoked' => 1]);
            return null;
        }

        DB::table('refresh_tokens')
            ->where('jti', '=', $jti)
            ->update(['revoked' => 1]);

        return $this->createPair($userId);
    }

    public function revokeAllForUser(int $userId): void
    {
        DB::table('refresh_tokens')
            ->where('user_id', '=', $userId)
            ->update(['revoked' => 1]);
    }
}
PHP;
    }

    private function routesTemplate(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

use App\Controllers\AuthController;
use Siro\Core\Middleware\CorsMiddleware;
use Siro\Core\Middleware\JsonMiddleware;

$app->router->get('/', function (): array {
    return [
        'success' => true,
        'message' => 'Siro API Framework is running',
        'data' => [
            'name' => 'Siro API Framework',
            'version' => \Siro\Core\Console::getVersion(),
            'php' => PHP_VERSION,
        ],
        'meta' => [],
    ];
});

$app->router->get('/health', function (): array {
    return [
        'success' => true,
        'message' => 'OK',
        'data' => [
            'status' => 'alive',
            'time' => date('c'),
        ],
    ];
});

$app->router->get('/health/ready', function (): array {
    $dbOk = false;
    $cacheOk = false;
    try {
        \Siro\Core\Database::connection()->query('SELECT 1');
        $dbOk = true;
    } catch (\Throwable) {
    }
    return [
        'success' => true,
        'message' => 'OK',
        'data' => [
            'status' => $dbOk ? 'ready' : 'degraded',
            'database' => $dbOk ? 'connected' : 'unreachable',
            'time' => date('c'),
        ],
    ];
});

$app->router->group('/api', [CorsMiddleware::class], function (\Siro\Core\Router $router): void {
    $router->post('/auth/register', [AuthController::class, 'register'])
        ->middleware([JsonMiddleware::class, 'throttle:30,1']);

    $router->post('/auth/login', [AuthController::class, 'login'])
        ->middleware([JsonMiddleware::class, 'throttle:60,1']);

    $router->post('/auth/refresh', [AuthController::class, 'refresh'])
        ->middleware([JsonMiddleware::class, 'throttle:30,1']);

    $router->post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])
        ->middleware([JsonMiddleware::class, 'throttle:10,1']);

    $router->post('/auth/reset-password', [AuthController::class, 'resetPassword'])
        ->middleware([JsonMiddleware::class, 'throttle:10,1']);

    $router->post('/auth/verify-email', [AuthController::class, 'verifyEmail'])
        ->middleware([JsonMiddleware::class, 'throttle:10,1']);

    $router->get('/auth/me', [AuthController::class, 'me'])
        ->middleware(['auth', 'throttle:120,1']);

    $router->post('/auth/logout', [AuthController::class, 'logout'])
        ->middleware(['auth', 'throttle:60,1']);
});
PHP;
    }

    private function createUsersMigrationTemplate(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

use Siro\Core\Schema;
use Siro\Core\DB\Blueprint;

return new class
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('email')->unique();
            $t->string('password');
            $t->smallint('status')->default(1);
            // P0-5: --with-rbac needs a role to check ('auth:admin' 403s
            // every user when the column does not exist).
            $t->string('role', 50)->default('user');
            $t->integer('token_version')->default(1);
            $t->integer('login_attempts')->default(0);
            $t->timestamp('locked_until')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::drop('users');
    }
};
PHP;
    }

    private function jobsMigrationTemplate(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

use Siro\Core\Schema;
use Siro\Core\DB\Blueprint;

return new class
{
    public function up(): void
    {
        Schema::create('jobs', function (Blueprint $t) {
            $t->id();
            $t->string('job');
            $t->text('data');
            $t->integer('attempts')->default(0);
            $t->integer('max_attempts')->default(3);
            $t->integer('priority')->default(0);
            $t->integer('timeout')->default(120);
            $t->bigint('available_at')->default(0);
            $t->bigint('locked_until')->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('failed_jobs', function (Blueprint $t) {
            $t->id();
            $t->string('job');
            $t->text('data');
            $t->text('error');
            $t->timestamp('failed_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::drop('failed_jobs');
        Schema::drop('jobs');
    }
};
PHP;
    }

    private function refreshTokenMigrationTemplate(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

use Siro\Core\Schema;
use Siro\Core\DB\Blueprint;

return new class
{
    public function up(): void
    {
        Schema::create('refresh_tokens', function (Blueprint $t) {
            $t->id();
            $t->string('jti', 64)->unique();
            $t->bigint('user_id');
            $t->smallint('revoked')->default(0);
            $t->timestamp('expires_at');
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        Schema::drop('refresh_tokens');
    }
};
PHP;
    }

    private function authFieldsMigrationTemplate(): string
    {
        return <<<'PHP'
<?php

declare(strict_types=1);

use Siro\Core\Schema;
use Siro\Core\DB\Blueprint;

return new class
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->timestamp('email_verified_at')->nullable();
            $t->string('verification_token', 64)->nullable();
            $t->string('password_reset_token', 64)->nullable();
            $t->timestamp('password_reset_expires_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropColumn('users', 'email_verified_at');
        Schema::dropColumn('users', 'verification_token');
        Schema::dropColumn('users', 'password_reset_token');
        Schema::dropColumn('users', 'password_reset_expires_at');
    }
};
PHP;
    }
}
