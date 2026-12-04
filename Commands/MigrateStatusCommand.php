<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

use PDO;
use Siro\Core\Database;
use Siro\Core\Env;
use Throwable;

final class MigrateStatusCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport;

    public function __construct(private readonly string $basePath)
    {
    }

    /**
 * Show migration status table.
 *
 * Displays all migration files with their current status
 * (applied/pending) and batch number.
 *
 * @package Siro\Core\Commands
 * @param array<int, string> $args
 */
    public function run(array $args): int
    {
        $showPending = false;
        foreach ($args as $arg) {
            if ($arg === '--pending') {
                $showPending = true;
            }
        }

        Env::load($this->basePath . DIRECTORY_SEPARATOR . '.env');

        // Preflight check
        $this->checkRequiredExtensions();

        /** @var array<string, mixed> $config */
        $config = require $this->basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
        Database::configure($config);

        try {
            $pdo = Database::connection();
        } catch (Throwable $e) {
            // See MigrateFreshCommand: Database::connection() throws
            // DB\DatabaseConnectionException (RuntimeException), not
            // PDOException — the old catch never fired.
            fwrite(STDERR, "Error: Cannot connect to database\n");
            fwrite(STDERR, "Details: " . $e->getMessage() . "\n");
            fwrite(STDERR, "\nPlease check:\n");
            fwrite(STDERR, "  1. Your .env DB configuration (DB_HOST, DB_PORT, DB_DATABASE)\n");
            fwrite(STDERR, "  2. Database server is running and accessible\n");
            fwrite(STDERR, "  3. Network connectivity and firewall settings\n");
            exit(1);
        }

        $this->ensureMigrationTable($pdo);

        $migrationDir = $this->basePath . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
        $files = glob($migrationDir . DIRECTORY_SEPARATOR . '*.php') ?: [];
        sort($files);

        $applied = $this->appliedMigrations($pdo);

        $rows = [];
        foreach ($files as $file) {
            $name = basename($file);
            $isApplied = isset($applied[$name]);
            if ($showPending && $isApplied) {
                continue;
            }
            $status = $isApplied ? '[Y]' : '[N]';
            $batch = $isApplied ? (string) $applied[$name] : '-';

            $rows[] = [$status, $name, $batch];
        }

        $this->table(['', 'Migration', 'Batch'], $rows);

        if ($rows === []) {
            $this->write('No pending migrations.');
        }

        return 0;
    }

    private function ensureMigrationTable(PDO $pdo): void
    {
        $driverAttr = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $driver = is_string($driverAttr) ? $driverAttr : 'mysql';

        $sql = match ($driver) {
            'pgsql' =>
                'CREATE TABLE IF NOT EXISTS migrations (id BIGSERIAL PRIMARY KEY, migration VARCHAR(255) NOT NULL ' .
                'UNIQUE,' .
                ' batch INT NOT NULL DEFAULT 1, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)',
            default =>
                'CREATE TABLE IF NOT EXISTS migrations (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, migration ' .
                'VARCHAR(255) NOT NULL UNIQUE,' .
                ' batch INT NOT NULL DEFAULT 1, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)',
        };

        $pdo->exec($sql);

        $driverAttr = $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $driver = is_string($driverAttr) ? $driverAttr : 'mysql';
        if ($driver === 'pgsql') {
            $pdo->exec('ALTER TABLE migrations ADD COLUMN IF NOT EXISTS batch INT NOT NULL DEFAULT 1');
        } else {
            try {
                $pdo->exec('ALTER TABLE migrations ADD COLUMN batch INT NOT NULL DEFAULT 1');
            } catch (Throwable) {
                // already exists
            }
        }
    }

    /** @return array<string, int> */
    private function appliedMigrations(PDO $pdo): array
    {
        $stmt = $pdo->query('SELECT migration, batch FROM migrations ORDER BY id ASC');
        if ($stmt === false) {
            return [];
        }
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $result = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $migration = $this->safeStr($row['migration'] ?? '');
            if ($migration === '') {
                continue;
            }
            $batchVal = $row['batch'] ?? 0;
            $result[$migration] = is_numeric($batchVal) ? (int) $batchVal : 0;
        }

        return $result;
    }

    private function checkRequiredExtensions(): void
    {
        $required = ['pdo', 'json'];
        $missing = [];

        foreach ($required as $ext) {
            if (!extension_loaded($ext)) {
                $missing[] = $ext;
            }
        }

        $dbConnection = strtolower((string) Env::get('DB_CONNECTION', 'mysql'));
        $pdoDriver = match ($dbConnection) {
            'pgsql' => 'pdo_pgsql',
            'sqlite' => 'pdo_sqlite',
            default => 'pdo_mysql',
        };

        if (!extension_loaded($pdoDriver)) {
            $missing[] = $pdoDriver . " (for {$dbConnection})";
        }

        if ($missing !== []) {
            fwrite(STDERR, "Error: Missing required PHP extensions: " . implode(', ', $missing) . PHP_EOL);
            fwrite(STDERR, "Please install them or update your php.ini configuration." . PHP_EOL);
            exit(1);
        }
    }
}
