<?php

declare(strict_types=1);

namespace Siro\Core\DB;

use PDO;
use PDOException;
use PDOStatement;
use RuntimeException;
use Siro\Core\Cache;
use Siro\Core\Env;
use Siro\Core\Logger;
use Siro\Core\DB\QueryBuilder;

final class DatabaseInstance implements DatabaseInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $configs = [];
    private string $defaultConnection = 'default';
    /** @var array<string, PDO> */
    private array $pdoInstances = [];
    private int $queryCacheTtl = 0;
    private int $transactionDepth = 0;
    private int $slowQueryThreshold = 100;
    private bool $queryCaptureEnabled = false;
    /** @var array<int, array{sql:string,bindings:array<int|string,mixed>,time_ms:float,rows:int,connection:string}> */
    private array $capturedQueries = [];

    /** @param array<string, mixed> $config */
    public function configure(array $config, string $name = 'default'): void
    {
        $previous = $this->configs[$name] ?? null;
        $this->configs[$name] = $config;
        $threshold = $config['slow_query_threshold'] ?? 100;
        $this->slowQueryThreshold = max(0, is_numeric($threshold) ? (int) $threshold : 100);
        // Only an explicit capture_queries key changes capture state:
        // configure() runs on every boot and must not silently disable
        // capture that App enabled for tracing (UAT 2026-12-13).
        if (array_key_exists('capture_queries', $config)) {
            $this->queryCaptureEnabled = (bool) $config['capture_queries'];
        }

        // If the connection parameters changed, drop any cached PDO for this
        // connection (read + write) so the next connection() call rebuilds
        // from the new config instead of silently reusing the old one.
        if ($previous !== null && $previous !== $config) {
            unset($this->pdoInstances[$name], $this->pdoInstances[$name . ':write']);
            $this->preparedStatements = [];
            if ($name === $this->defaultConnection) {
                $this->capturedQueries = [];
            }
        } elseif ($name === $this->defaultConnection) {
            $this->capturedQueries = [];
        }
    }

    public function default(string $name): void
    {
        $this->defaultConnection = $name;
    }

    public function connection(?string $name = null, bool $write = false): PDO
    {
        $name ??= $this->defaultConnection;
        $cacheKey = $write ? $name . ':write' : $name;

        if (isset($this->pdoInstances[$cacheKey])) {
            return $this->pdoInstances[$cacheKey];
        }

        $config = $this
            ->configs[$name] ?? throw new RuntimeException("Database connection '{$name}' is not configured.");

        $driver = is_string($config['driver'] ?? null) ? $config['driver'] : 'mysql';
        // Use read_host for read queries when configured (write=false means read)
        $useReadHost = !$write && isset($config['read_host']) && is_string($config['read_host']) &&
            $config['read_host'] !== '';
        $host = $useReadHost ? $config['read_host'] : (is_string($config['host'] ?? null) ? $config['host'] :
            '127.0.0.1');
        $portVal = $useReadHost && isset($config['read_port']) ? $config['read_port'] : ($config['port'] ??
            match ($driver) {
            'pgsql', 'postgres', 'postgresql' => 5432,
            'sqlite' => 0,
            default => 3306,
            });
        $port = is_numeric($portVal) ? (int) $portVal : 3306;
        $database = is_string($config['database'] ?? null) ? $config['database'] : '';
        $username = is_string($config['username'] ?? null) ? $config['username'] : '';
        $password = is_string($config['password'] ?? null) ? $config['password'] : '';
        $charset = is_string($config['charset'] ?? null) ? $config['charset'] : 'utf8mb4';

        $dsn = match ($driver) {
            'mysql' => sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', $host, $port, $database, $charset),
            'pgsql', 'postgres', 'postgresql' => sprintf(
                'pgsql:host=%s;port=%d;dbname=%s;options=\'--client_encoding=%s\'',
                $host,
                $port,
                $database,
                $this->pgsqlCharset($charset)
            ),
            'sqlite' => sprintf('sqlite:%s', $database === ':memory:' ? ':memory:' : $this
                ->resolveSqlitePath($database)),
            default => throw new RuntimeException(sprintf('Unsupported DB driver: %s', $driver)),
        };

        $persistent = isset($config['persistent']) && $config['persistent'] === true;
        $emulatePrepares = $persistent || $driver === 'sqlite';

        $pdoOptions = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_PERSISTENT => $persistent,
            PDO::ATTR_EMULATE_PREPARES => false,
        ];

        try {
            $pdo = $driver === 'sqlite'
                ? new PDO($dsn, null, null, $pdoOptions)
                : new PDO($dsn, $username, $password, $pdoOptions);
        } catch (PDOException $e) {
            Logger::error('Database connection failed: ' . $e
                ->getMessage() . " ({$driver}:{$host}:{$port}/{$database})");
            throw new DatabaseConnectionException($driver, $host, $port, $e->getMessage());
        }

        $this->pdoInstances[$cacheKey] = $pdo;
        return $pdo;
    }

    public function purge(?string $name = null): void
    {
        if ($name === null) {
            $this->pdoInstances = [];
            $this->configs = [];
            $this->capturedQueries = [];
            $this->preparedStatements = [];
            $this->transactionDepth = 0;
            return;
        }
        unset($this->pdoInstances[$name], $this->configs[$name]);
        $this->preparedStatements = [];
    }

    public function purgeAll(): void
    {
        $this->pdoInstances = [];
        $this->configs = [];
        $this->capturedQueries = [];
        $this->preparedStatements = [];
        $this->transactionDepth = 0;
        $this->defaultConnection = 'default';
        $this->queryCacheTtl = 0;
        QueryBuilder::resetDriverNames();
        \Siro\Core\Schema::resetPdo();
    }

    /** @return array<int, string> */
    public function connections(): array
    {
        return array_keys($this->configs);
    }

    /**
     * PostgreSQL rejects MySQL charset names: utf8mb4/utf8mb3/utf8 are not
     * valid client_encoding values (FATAL: invalid value for parameter
     * "client_encoding"). Map them to UTF8; any other charset is passed
     * through unchanged so an explicitly configured PostgreSQL encoding
     * (e.g. LATIN1) keeps working.
     */
    private function pgsqlCharset(string $charset): string
    {
        return match (strtolower($charset)) {
            'utf8mb4', 'utf8mb3', 'utf8' => 'UTF8',
            default => $charset,
        };
    }

    private function resolveSqlitePath(string $path): string
    {
        if (DIRECTORY_SEPARATOR === '/' && str_starts_with($path, '/')) {
            return $path;
        }
        if (DIRECTORY_SEPARATOR === '\\' && preg_match('/^[A-Z]:\\\\/i', $path)) {
            return $path;
        }
        $basePath = '';
        if (defined('SIRO_BASE_PATH')) {
            $v = SIRO_BASE_PATH;
            $basePath = is_string($v) ? $v : '';
        } elseif (defined('BASE_PATH')) {
            $v = BASE_PATH;
            $basePath = is_string($v) ? $v : '';
        } else {
            $basePath = (string) getcwd();
        }
        return rtrim($basePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . ltrim($path, './');
    }

    /** @return array<int, array{sql:string,bindings:array<int|string,mixed>,time_ms:float,rows:int,connection:string}> */
    public function getCapturedQueries(): array
    {
        return $this->capturedQueries;
    }

    /** @return array<int, array{sql:string,count:int,total_ms:float}> */
    public function getNPlusOneQueries(int $threshold = 2): array
    {
        $groups = [];
        foreach ($this->capturedQueries as $query) {
            if (!preg_match('/^\s*SELECT\b/i', $query['sql'])) {
                continue;
            }
            $shape = preg_replace('/\b(?:\d+(?:\.\d+)?|\'[^\']*\'|"[^"]*")\b/', '?', $query['sql']);
            $shape = is_string($shape) ? preg_replace('/\s+/', ' ', trim($shape)) : $query['sql'];
            if (!is_string($shape)) {
                continue;
            }
            if (!isset($groups[$shape])) {
                $groups[$shape] = ['sql' => $shape, 'count' => 0, 'total_ms' => 0.0];
            }
            $groups[$shape]['count']++;
            $groups[$shape]['total_ms'] += $query['time_ms'];
        }
        return array_values(array_filter(
            $groups,
            static fn(array $group): bool => $group['count'] >= max(2, $threshold)
        ));
    }

    public function resetCapturedQueries(): void
    {
        $this->capturedQueries = [];
    }

    public function enableQueryCapture(bool $enabled = true): void
    {
        $this->queryCaptureEnabled = $enabled;
        if ($enabled) {
            $this->capturedQueries = [];
        }
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function select(string $sql, array $params = [], ?string $connection = null): array
    {
        $ttl = $this->pullQueryCacheTtl();
        if ($ttl > 0) {
            $cacheKey = $this->queryCacheKey('select', $sql, $params);
            /** @var array<int, array<string, mixed>> $cached */
            $cached = Cache::remember($cacheKey, $ttl, function () use ($sql, $params, $connection): array {
                $stmt = $this->prepareAndExecute($sql, $params, $connection);
                $rows = $stmt->fetchAll();
                $stmt->closeCursor();
                return $rows;
            });
            return $cached;
        }
        $stmt = $this->prepareAndExecute($sql, $params, $connection);
        /** @var array<int, array<string, mixed>> $result */
        $result = $stmt->fetchAll();
        // Release the cursor: on SQLite a statement that has not stepped
        // past its last row keeps a SHARED read lock on the database file
        // for the lifetime of the (cached) statement, blocking every other
        // connection's write with "database is locked".
        $stmt->closeCursor();
        return $result;
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<string, mixed>|null
     */
    public function first(string $sql, array $params = [], ?string $connection = null): ?array
    {
        $ttl = $this->pullQueryCacheTtl();
        if ($ttl > 0) {
            $cacheKey = $this->queryCacheKey('first', $sql, $params);
            $fetcher = function () use ($sql, $params, $connection): ?array {
                $stmt = $this->prepareAndExecute($sql, $params, $connection);
                $row = $stmt->fetch();
                $stmt->closeCursor();
                return is_array($row) ? $row : null;
            };
            /** @var array<string, mixed>|null $cached */
            $cached = Cache::remember($cacheKey, $ttl, $fetcher);
            return $cached;
        }
        $stmt = $this->prepareAndExecute($sql, $params, $connection);
        /** @var array<string, mixed>|false $row */
        $row = $stmt->fetch();
        // A single fetch() does NOT step the statement past its last row,
        // so without closeCursor() the (cached) statement keeps its SQLite
        // SHARED read lock and every other connection's write fails with
        // "database is locked" until the statement is re-executed or purged.
        $stmt->closeCursor();
        return $row !== false ? $row : null;
    }

    /** @param array<int|string, mixed> $params */
    public function execute(string $sql, array $params = [], ?string $connection = null): int
    {
        $stmt = $this->prepareAndExecute($sql, $params, $connection);
        $count = $stmt->rowCount();
        $stmt->closeCursor();
        return $count;
    }

    public function exec(string $sql, ?string $connection = null): int
    {
        $pdo = $this->connection($connection);
        $start = microtime(true);
        $affected = $pdo->exec($sql);
        $elapsed = (microtime(true) - $start) * 1000;
        $connName = $connection ?? $this->defaultConnection;
        if ($this->queryCaptureEnabled) {
            $this->capturedQueries[] = [
                'sql' => $sql,
                'bindings' => [],
                'time_ms' => round($elapsed, 2),
                'rows' => $affected !== false ? $affected : 0,
                'connection' => $connName,
            ];
        }
        if ($elapsed > $this->slowQueryThreshold) {
            Logger::error(new \RuntimeException(sprintf(
                'Slow query (%.2fms) [%s]: %s',
                $elapsed,
                $connName,
                $sql
            )));
        }
        return $affected !== false ? $affected : 0;
    }

    public function cache(int $ttl = 60): static
    {
        $this->queryCacheTtl = max(0, $ttl);
        return $this;
    }

    public function table(string $table, ?string $connection = null): QueryBuilder
    {
        return (new QueryBuilder($table))->connection($connection ?? $this->defaultConnection);
    }

    public function transaction(callable $callback, ?string $connection = null): mixed
    {
        $connName = $connection ?? $this->defaultConnection;
        $pdo = $this->connection($connName);
        $isRoot = $this->transactionDepth === 0;
        $savepoint = 'siro_sp_' . $connName . '_' . $this->transactionDepth;

        if ($isRoot) {
            $pdo->beginTransaction();
        } else {
            $pdo->exec('SAVEPOINT ' . $savepoint);
        }

        $this->transactionDepth++;
        try {
            $result = $callback();
            $this->transactionDepth--;
            if ($isRoot) {
                $pdo->commit();
            } else {
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
            return $result;
        } catch (\Throwable $e) {
            $this->transactionDepth = max(0, $this->transactionDepth - 1);
            if ($isRoot) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
            } else {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
            }
            throw $e;
        }
    }

    /**
     * @param array<int|string, mixed> $params
     * @return array<int, array<string, mixed>>
     */
    public function selectCached(
        string $sql,
        array $params,
        int $ttl,
        string $cachePrefix = 'qb:default:',
        ?string $connection = null
    ): array {
        $ttl = max(0, $ttl);
        if ($ttl === 0) {
            return $this->select($sql, $params, $connection);
        }
        $normalizedPrefix = rtrim(trim($cachePrefix), ':') . ':';
        $cacheKey = $normalizedPrefix . sha1('qb_select|' . $sql . '|' . json_encode(
            $params,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
        /** @var array<int, array<string, mixed>> $cached */
        $cached = Cache::remember($cacheKey, $ttl, function () use ($sql, $params, $connection): array {
            $stmt = $this->prepareAndExecute($sql, $params, $connection);
            $rows = $stmt->fetchAll();
            $stmt->closeCursor();
            return $rows;
        });
        return $cached;
    }

    /** @var array<string, PDOStatement> */
    private array $preparedStatements = [];

    /** @param array<int|string, mixed> $params */
    private function prepareAndExecute(string $sql, array $params, ?string $connection = null): PDOStatement
    {
        $start = microtime(true);
        $stmtHash = sha1($sql) . ($connection ?? $this->defaultConnection);
        if (isset($this->preparedStatements[$stmtHash])) {
            $stmt = $this->preparedStatements[$stmtHash];
        } else {
            $stmt = $this->connection($connection)->prepare($sql);
            if (count($this->preparedStatements) > 500) {
                array_shift($this->preparedStatements);
            }
            $this->preparedStatements[$stmtHash] = $stmt;
        }

        $exception = null;
        try {
            $stmt->execute($params);
        } catch (\Throwable $e) {
            $exception = $e;
        }

        $elapsed = (microtime(true) - $start) * 1000;

        $rows = 0;
        $isSelect = stripos(trim($sql), 'SELECT') === 0;
        if (!$isSelect) {
            try {
                $rows = $stmt->rowCount();
            } catch (\Throwable $e) {
                Logger::error(new \RuntimeException('Failed to get rowCount: ' . $e->getMessage()));
            }
        }

        $connName = $connection ?? $this->defaultConnection;
        if ($this->queryCaptureEnabled) {
            $this->capturedQueries[] = [
                'sql' => $sql,
                'bindings' => $params,
                'time_ms' => round($elapsed, 2),
                'rows' => $rows,
                'connection' => $connName,
            ];
        }

        if ($elapsed > $this->slowQueryThreshold) {
            $redactedParams = array_map(function (mixed $value, string|int $key): mixed {
                if (is_string($key) && preg_match('/^(password|token|secret|key|otp|code)$/i', $key)) {
                    return '***REDACTED***';
                }
                return $value;
            }, $params, array_keys($params));
            Logger::error(new \RuntimeException(sprintf(
                'Slow query (%.2fms) [%s]: %s | Bindings: %s',
                $elapsed,
                $connName,
                $sql,
                json_encode($redactedParams, JSON_UNESCAPED_UNICODE)
            )));
        }

        if ($exception !== null) {
            throw $exception;
        }

        return $stmt;
    }

    private function pullQueryCacheTtl(): int
    {
        $ttl = $this->queryCacheTtl;
        $this->queryCacheTtl = 0;
        return $ttl;
    }

    /** @param array<int|string, mixed> $params */
    private function queryCacheKey(string $type, string $sql, array $params): string
    {
        return 'db:' . sha1($type . '|' . $sql . '|' . json_encode(
            $params,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        ));
    }

    /** @var array<string, int> */
    private array $txDepth = [];

    /** @var array<string, array<int, array{sp:?string}>> */
    private array $txStack = [];

    public function beginNested(?string $connName = null): void
    {
        $connName ??= $this->defaultConnection;
        $pdo = $this->connection($connName);
        $depth = $this->txDepth[$connName] ?? 0;

        if ($depth === 0 && !$pdo->inTransaction()) {
            $pdo->beginTransaction();
            $this->txStack[$connName][] = ['sp' => null];
        } else {
            $sp = 'siro_sp_' . $connName . '_' . $depth . '_' . bin2hex(random_bytes(3));
            $pdo->exec('SAVEPOINT ' . $sp);
            $this->txStack[$connName][] = ['sp' => $sp];
        }
        $this->txDepth[$connName] = $depth + 1;
    }

    public function commitNested(?string $connName = null): void
    {
        $connName ??= $this->defaultConnection;
        $depth = $this->txDepth[$connName] ?? 0;
        if ($depth === 0) {
            return;
        }
        $pdo = $this->connection($connName);
        $stack = $this->txStack[$connName] ?? [];
        $frame = array_pop($stack);
        $this->txStack[$connName] = $stack;
        $this->txDepth[$connName] = max(0, $depth - 1);

        if (($frame['sp'] ?? null) === null) {
            $pdo->commit();
        } else {
            $pdo->exec('RELEASE SAVEPOINT ' . $frame['sp']);
        }
    }

    public function rollBackNested(?string $connName = null): void
    {
        $connName ??= $this->defaultConnection;
        $depth = $this->txDepth[$connName] ?? 0;
        if ($depth === 0) {
            return;
        }
        $pdo = $this->connection($connName);
        $stack = $this->txStack[$connName] ?? [];
        $frame = array_pop($stack);
        $this->txStack[$connName] = $stack;
        $this->txDepth[$connName] = max(0, $depth - 1);

        if (($frame['sp'] ?? null) === null) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } else {
            $pdo->exec('ROLLBACK TO SAVEPOINT ' . $frame['sp']);
            $pdo->exec('RELEASE SAVEPOINT ' . $frame['sp']);
        }
    }

    public function txDepth(?string $connName = null): int
    {
        return $this->txDepth[$connName ?? $this->defaultConnection] ?? 0;
    }
}
