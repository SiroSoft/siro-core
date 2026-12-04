<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

use Siro\Core\Database;
use Siro\Core\Lite\LiteConfig;

/**
 * Optimize SQLite database — ANALYZE, VACUUM, PRAGMA optimize (SQLite only).
 *
 * Usage: php siro db:optimize
 */
final class DbOptimizeCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport;

    public function __construct(private readonly string $basePath)
    {
    }

    /** @param array<int, string> $args */
    public function run(array $args): int
    {
        $config = $this->loadConfig();
        $driver = is_string($config['driver'] ?? null) ? $config['driver'] : '';

        if ($driver !== 'sqlite' && $driver !== 'siro_lite' && $driver !== 'mysql' && $driver !== 'mariadb') {
            $this->write('  ❌ db:optimize supports SQLite and MySQL databases.');
            return 1;
        }

        Database::configure($this->resolveDatabaseConfig($config));
        try {
            $pdo = Database::connection();
        } catch (\Throwable $e) {
            $this->write('  ❌ Cannot connect to database: ' . $e->getMessage());
            return 1;
        }

        if ($driver === 'mysql' || $driver === 'mariadb') {
            return $this->runMysql($pdo);
        }

        $liteConfig = new LiteConfig();
        $liteConfig->loadFromConfig($config);

        $this->write('');
        $this->write('  ⚡ Database Optimization');
        $this->write('  ' . str_repeat('=', 40));

        $ok = true;

        // ANALYZE
        try {
            $pdo->exec('ANALYZE');
            $this->write('  ✅ ANALYZE completed');
        } catch (\Throwable $e) {
            $this->write('  ❌ ANALYZE failed: ' . $e->getMessage());
            $ok = false;
        }

        $before = 0;
        $dbPath = $this->resolveDbPath($config);
        if ($dbPath !== null && file_exists($dbPath)) {
            $before = (int) filesize($dbPath);
        }

        // VACUUM
        try {
            $pdo->exec('VACUUM');
            $this->write('  ✅ VACUUM completed');
        } catch (\Throwable $e) {
            $this->write('  ❌ VACUUM failed: ' . $e->getMessage());
            $ok = false;
        }

        if ($dbPath !== null && file_exists($dbPath)) {
            $after = (int) filesize($dbPath);
            if ($before > 0 && $after > 0) {
                $saved = round((($before - $after) / $before) * 100, 1);
                $beforeMb = round($before / 1048576, 1);
                $afterMb = round($after / 1048576, 1);
                $this->write('  📦 Size: ' . $beforeMb . ' MB → ' . $afterMb . ' MB (-' . $saved . '%)');
            }
        }

        // PRAGMA optimize
        try {
            $pdo->exec('PRAGMA optimize');
            $this->write('  ✅ Statistics refreshed (PRAGMA optimize)');
        } catch (\Throwable $e) {
            $this->write('  ⚠ PRAGMA optimize: ' . $e->getMessage());
        }

        $this->write('  ' . str_repeat('-', 40));
        $this->write('  ' . ($ok ? '✅ Optimization complete' : '⚠ Some steps failed'));
        $this->write('');

        return $ok ? 0 : 1;
    }

    /** @return array<string, mixed> */
    private function loadConfig(): array
    {
        $configPath = $this->basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
        if (!file_exists($configPath)) {
            return ['driver' => 'sqlite'];
        }
        $config = require $configPath;
        if (!is_array($config)) {
            return ['driver' => 'sqlite'];
        }
        /** @var array<string, mixed> $config */
        return $config;
    }

    /**
     * Rewrite a relative SQLite `database` path to an absolute one
     * against the project root before the config reaches
     * Database::configure(). Without this, PDO resolves the relative
     * path against the process CWD, so a skeleton app run from another
     * directory silently connects to a different database than the one
     * resolveDbPath() reports on. MySQL/MariaDB configs (database is a
     * name, not a path) and ':memory:' pass through unchanged.
     *
     * @param array<string, mixed> $config
     * @return array<string, mixed>
     */
    private function resolveDatabaseConfig(array $config): array
    {
        $driver = is_string($config['driver'] ?? null) ? $config['driver'] : '';
        if ($driver !== 'sqlite' && $driver !== 'siro_lite') {
            return $config;
        }
        $resolved = $this->resolveDbPath($config);
        if ($resolved !== null) {
            $config['database'] = $resolved;
        }
        return $config;
    }

    /** @param array<string, mixed> $config */
    private function resolveDbPath(array $config): ?string
    {
        $database = is_string($config['database'] ?? null) ? $config['database'] : '';
        if ($database === '' || $database === ':memory:') {
            return null;
        }
        if (DIRECTORY_SEPARATOR === '/' && str_starts_with($database, '/')) {
            return $database;
        }
        if (DIRECTORY_SEPARATOR === '\\' && preg_match('/^[A-Z]:\\\\/i', $database)) {
            return $database;
        }
        return rtrim($this->basePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($database, './');
    }

    private function runMysql(\PDO $pdo): int
    {
        $this->write('');
        $this->write('  ⚡ MySQL Optimization');
        $this->write('  ' . str_repeat('=', 40));

        $ok = true;

        try {
            $an = $pdo
                ->query('ANALYZE TABLE users, products, categories, orders, posts, tags, refresh_tokens, api_keys, ' .
                'jobs');
            if ($an !== false) {
                $an->fetchAll(\PDO::FETCH_ASSOC);
            }
            $this->write('  ✅ ANALYZE completed');
        } catch (\Throwable $e) {
            // Fall back to schema-wide ANALYZE (requires table list)
            try {
                $an2 = $pdo->query('ANALYZE');
                if ($an2 !== false) {
                    $an2->fetchAll(\PDO::FETCH_ASSOC);
                }
                $this->write('  ✅ ANALYZE completed');
            } catch (\Throwable $e2) {
                $this->write('  ❌ ANALYZE failed: ' . $e2->getMessage());
                $ok = false;
            }
        }

        try {
            $opt = $pdo
                ->query('OPTIMIZE TABLE users, products, categories, orders, posts, tags, refresh_tokens, api_keys, ' .
                'jobs');
            if ($opt !== false) {
                $opt->fetchAll(\PDO::FETCH_ASSOC);
            }
            $this->write('  ✅ OPTIMIZE TABLE completed');
        } catch (\Throwable $e) {
            $this->write('  ❌ OPTIMIZE TABLE failed: ' . $e->getMessage());
            $ok = false;
        }

        $this->write('  ' . str_repeat('-', 40));
        $this->write('  ' . ($ok ? '✅ Optimization complete' : '⚠ Some steps failed'));
        $this->write('');

        return $ok ? 0 : 1;
    }
}
