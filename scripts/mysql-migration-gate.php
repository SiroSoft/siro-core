#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Live-MySQL migration gate (M20, audit #3).
 *
 * Runs the framework's generated migrations against a REAL MySQL 8.0
 * server and fails loudly on any error. The PHPUnit suite runs on SQLite,
 * so without this gate a migration that MySQL rejects — e.g. a
 * Blueprint auto-generated index name longer than MySQL's 64-byte
 * identifier limit (ERROR 1059 (42000), live-proven in audit #3) — stays
 * green in CI and only fails on the production engine.
 *
 * What it runs, in order, inside a scratch database (created fresh, dropped
 * afterwards unless --keep-db is passed):
 *   1. Every migration file in <repo>/database/migrations/*.php, via its
 *      real up(PDO $db) entry point.
 *   2. Blueprint-compiled MySQL DDL mirroring the framework's generators:
 *      make:auth (users / jobs / failed_jobs / refresh_tokens),
 *      make:queue-table (jobs / failed_jobs, raw MySQL DDL), and the
 *      make:migration template shape.
 *   3. The M20 regression probes: the audit #3 133-char auto index name
 *      (inline CREATE, standalone CREATE INDEX via compileAlter, and the
 *      unique-constraint form). On unfixed code these fail with
 *      ERROR 1059; on fixed code they execute and the capped name is
 *      verified to be <= 64 bytes.
 *
 * Configuration (all optional; no password is ever printed):
 *   MYSQL_GATE_HOST / TEST_DB_HOST        MySQL host.            Default: 127.0.0.1
 *   MYSQL_GATE_PORT / TEST_DB_PORT        MySQL port.            Default: 3306
 *   MYSQL_GATE_SOCKET                     Unix socket path.      Default: /var/run/mysqld/mysqld.sock
 *                        when that socket exists (stock Ubuntu MySQL: root
 *                        authenticates via auth_socket, so TCP login as
 *                        root is refused), else TCP. Set to '' to force TCP.
 *   MYSQL_GATE_USER / TEST_DB_USERNAME    MySQL user.            Default: root
 *   MYSQL_GATE_PASSWORD / TEST_DB_PASSWORD MySQL password.       Default: (empty)
 *   MYSQL_GATE_DATABASE                   Scratch database name. Default: siro_audit3_m20
 *   MYSQL_GATE_EVIDENCE_FILE              Optional path to write a JSON
 *                        evidence file ({status, passed, failed, failures,
 *                        mysql_version, started/finished UTC}).
 * (MYSQL_GATE_* takes precedence; TEST_DB_* is the Siro EC precedent's
 * naming and is accepted as a fallback.)
 *
 * Usage:
 *   php scripts/mysql-migration-gate.php [--keep-db]
 *
 * Exit codes: 0 = PASS (all migrations + generated DDL executed on live MySQL);
 *             1 = FAIL (a migration/statement broke on MySQL — failing
 *                 statement + server error printed);
 *             2 = BLOCKED (no usable MySQL 8.0 server reachable, pdo_mysql
 *                 missing, or the autoloader resolves framework classes
 *                 from outside this checkout).
 *
 * This script is intentionally standalone: it does NOT edit or depend on
 * scripts/release-check.php (owned by the cli lane); the coordinator wires
 * its invocation into the release gate at assembly.
 */

use Siro\Core\DB\Blueprint;

require_once __DIR__ . '/../vendor/autoload.php';

$keepDb = in_array('--keep-db', $argv, true);
$startedAt = gmdate('Y-m-d\TH:i:s\Z');
$evidenceFile = (string) (getenv('MYSQL_GATE_EVIDENCE_FILE') ?: '');

$repoRoot = dirname(__DIR__);

// Guard: the autoloader must resolve framework classes from THIS checkout.
// A symlinked vendor/ from another checkout would silently run that
// checkout's Blueprint instead of this tree's — refuse rather than report
// a wrong result (same guard as the Siro EC precedent gate).
$blueprintFile = (new ReflectionClass(Blueprint::class))->getFileName();
if (!is_string($blueprintFile) || !str_starts_with($blueprintFile, $repoRoot . DIRECTORY_SEPARATOR)) {
    fwrite(STDERR, 'mysql-migration-gate: BLOCKED: autoloader resolves Blueprint outside ' . $repoRoot
        . ' (' . (string) $blueprintFile . "); run composer install in this checkout instead of symlinking vendor/\n");
    exit(2);
}

// MYSQL_GATE_* takes precedence; TEST_DB_* is the Siro EC precedent naming.
$env = static fn (string $gate, string $legacy, string $default): string => (string) (
    getenv($gate) !== false ? getenv($gate) : (getenv($legacy) !== false ? getenv($legacy) : $default)
);

$host = $env('MYSQL_GATE_HOST', 'TEST_DB_HOST', '127.0.0.1');
$port = (int) $env('MYSQL_GATE_PORT', 'TEST_DB_PORT', '3306');
// Default to the local unix socket when it exists: on stock Ubuntu MySQL
// the root account authenticates via auth_socket, so TCP login as root
// with an empty password is refused (SQLSTATE 1698) while the socket
// works. An explicit MYSQL_GATE_SOCKET overrides; set it to '' to force TCP.
$socketEnv = getenv('MYSQL_GATE_SOCKET');
$socket = $socketEnv !== false
    ? (string) $socketEnv
    : (file_exists('/var/run/mysqld/mysqld.sock') ? '/var/run/mysqld/mysqld.sock' : '');
$user = $env('MYSQL_GATE_USER', 'TEST_DB_USERNAME', 'root');
$password = $env('MYSQL_GATE_PASSWORD', 'TEST_DB_PASSWORD', '');
$database = (string) (getenv('MYSQL_GATE_DATABASE') ?: 'siro_audit3_m20');

$failures = 0;
$passed = 0;
$failureDetails = [];
$version = '';

function writeEvidence(string $status): void
{
    global $evidenceFile, $passed, $failures, $failureDetails, $startedAt, $version;
    if ($evidenceFile === '') {
        return;
    }
    $payload = [
        'status' => $status,
        'passed' => $passed,
        'failed' => $failures,
        'failures' => $failureDetails,
        'mysql_version' => $version ?? '',
        'started_at_utc' => $startedAt,
        'finished_at_utc' => gmdate('Y-m-d\TH:i:s\Z'),
    ];
    file_put_contents($evidenceFile, json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    out('  evidence written to ' . $evidenceFile);
}

function out(string $msg): void
{
    echo $msg . "\n";
}

function pass(string $label): void
{
    global $passed;
    $passed++;
    out('[PASS] ' . $label);
}

function fail(string $label, string $detail): void
{
    global $failures, $failureDetails;
    $failures++;
    $failureDetails[] = ['check' => $label, 'error' => $detail];
    out('[FAIL] ' . $label);
    out('       ' . $detail);
}

/** @param array<int, string> $statements */
function runStatements(PDO $pdo, string $label, array $statements): void
{
    foreach ($statements as $sql) {
        try {
            $pdo->exec($sql);
        } catch (PDOException $e) {
            fail($label, $e->getMessage());
            out('       SQL: ' . $sql);
            return;
        }
    }
    pass($label);
}

function runBlueprint(PDO $pdo, string $label, Blueprint $blueprint, bool $alter = false): void
{
    $statements = $alter ? $blueprint->compileAlter() : $blueprint->compileCreate();
    runStatements($pdo, $label, $statements);
}

out('MySQL migration gate — M20 (audit #3)');
out('  host: ' . ($socket !== '' ? 'socket ' . $socket : $host . ':' . $port));
out('  user: ' . $user);
out('  scratch database: ' . $database);
out('  repo: ' . $repoRoot);

if (!extension_loaded('pdo_mysql')) {
    fail('PDO mysql driver', 'The pdo_mysql extension is not loaded. Install php-mysql (php8.4-mysql).');
    writeEvidence('BLOCKED');
    exit(2);
}

$dsn = $socket !== ''
    ? "mysql:unix_socket={$socket};charset=utf8mb4"
    : "mysql:host={$host};port={$port};charset=utf8mb4";

try {
    $server = new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
} catch (PDOException $e) {
    fail('Connect to MySQL', $e->getMessage());
    out('       Is MySQL 8.0 running and reachable with MYSQL_GATE_* credentials?');
    writeEvidence('BLOCKED');
    exit(2);
}

$version = (string) $server->query('SELECT VERSION()')->fetchColumn();
out('  server version: ' . $version);
if (!str_starts_with($version, '8.0.')) {
    out('  WARNING: gate expects MySQL 8.0; got ' . $version . ' — results still apply, but re-check on 8.0.');
}

$server->exec("DROP DATABASE IF EXISTS `{$database}`");
$server->exec("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");

$dbDsn = $socket !== ''
    ? "mysql:unix_socket={$socket};dbname={$database};charset=utf8mb4"
    : "mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4";
$pdo = new PDO($dbDsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);

// ---------------------------------------------------------------------------
// 1. Repo migrations: database/migrations/*.php via the real up(PDO) path.
// ---------------------------------------------------------------------------
$migrationFiles = glob($repoRoot . '/database/migrations/*.php') ?: [];
sort($migrationFiles);
if ($migrationFiles === []) {
    out('[SKIP] No migration files under database/migrations/.');
}
foreach ($migrationFiles as $file) {
    $label = 'migration ' . basename($file);
    $instance = require $file;
    if (!is_object($instance) || !method_exists($instance, 'up')) {
        fail($label, 'Migration file does not return an object with an up() method.');
        continue;
    }
    try {
        $instance->up($pdo);
        pass($label);
    } catch (Throwable $e) {
        fail($label, $e->getMessage());
    }
}

// ---------------------------------------------------------------------------
// 2. Generator mirrors: Blueprint DDL as emitted by make:auth,
//    make:queue-table and the make:migration template.
// ---------------------------------------------------------------------------

// make:auth — users (unique email via Column::unique()).
$users = new Blueprint('gate_users', 'mysql');
$users->id();
$users->string('name');
$users->string('email')->unique();
$users->string('password');
$users->smallint('status')->default(1);
$users->timestamps();
runBlueprint($pdo, 'generator make:auth users', $users);

// make:auth — jobs + failed_jobs (no indexes).
$jobs = new Blueprint('gate_jobs', 'mysql');
$jobs->id();
$jobs->string('job');
$jobs->text('data');
$jobs->integer('attempts')->default(0);
$jobs->bigint('available_at')->default(0);
$jobs->timestamp('created_at')->useCurrent();
runBlueprint($pdo, 'generator make:auth jobs', $jobs);

$failedJobs = new Blueprint('gate_failed_jobs', 'mysql');
$failedJobs->id();
$failedJobs->string('job');
$failedJobs->text('data');
$failedJobs->text('error');
$failedJobs->timestamp('failed_at')->useCurrent();
runBlueprint($pdo, 'generator make:auth failed_jobs', $failedJobs);

// make:auth — refresh_tokens (unique jti).
$tokens = new Blueprint('gate_refresh_tokens', 'mysql');
$tokens->id();
$tokens->string('jti', 64)->unique();
$tokens->bigint('user_id');
$tokens->timestamp('expires_at');
$tokens->timestamp('created_at')->useCurrent();
runBlueprint($pdo, 'generator make:auth refresh_tokens', $tokens);

// make:migration template shape (id + name + timestamps, no indexes).
$template = new Blueprint('gate_widgets', 'mysql');
$template->id();
$template->string('name');
$template->timestamps();
runBlueprint($pdo, 'generator make:migration template', $template);

// make:queue-table — raw MySQL DDL (verbatim shape from the generator).
runStatements($pdo, 'generator make:queue-table jobs', [
    'CREATE TABLE IF NOT EXISTS gate_queue_jobs ('
    . 'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,'
    . 'job VARCHAR(255) NOT NULL, data TEXT NOT NULL,'
    . 'attempts INT NOT NULL DEFAULT 0, max_attempts INT NOT NULL DEFAULT 3,'
    . 'priority INT NOT NULL DEFAULT 0, timeout INT NOT NULL DEFAULT 120,'
    . 'available_at BIGINT NOT NULL DEFAULT 0, locked_until BIGINT DEFAULT NULL,'
    . 'created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,'
    . 'INDEX idx_jobs_available (available_at, locked_until),'
    . 'INDEX idx_jobs_priority (priority DESC, id ASC)'
    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
]);
runStatements($pdo, 'generator make:queue-table failed_jobs', [
    'CREATE TABLE IF NOT EXISTS gate_queue_failed_jobs ('
    . 'id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,'
    . 'job VARCHAR(255) NOT NULL, data TEXT NOT NULL, error TEXT NOT NULL,'
    . 'failed_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP'
    . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4',
]);

// ---------------------------------------------------------------------------
// 3. M20 regression probes — the audit #3 133-char auto index name.
//    On unfixed code these fail with ERROR 1059 (42000); on fixed code the
//    capped name (<= 64 bytes) executes and is verified below.
// ---------------------------------------------------------------------------
$longTable = 'very_long_table_name_for_orders';
$longColumns = [
    'customer_account_reference_number',
    'shipping_destination_postal_code',
    'billing_address_line_one',
];

$longIndex = new Blueprint($longTable, 'mysql');
foreach ($longColumns as $col) {
    $longIndex->string($col);
}
$longIndex->index($longColumns);
runBlueprint($pdo, 'M20 probe: long auto index (inline CREATE)', $longIndex);

$longUnique = new Blueprint($longTable . '_uq', 'mysql');
foreach ($longColumns as $col) {
    $longUnique->string($col);
}
$longUnique->unique($longColumns);
runBlueprint($pdo, 'M20 probe: long auto unique (inline CREATE)', $longUnique);

// compileAlter() emits ADD COLUMN for every column on the blueprint, so a
// pure add-index alter carries the index command only (no columns).
$longAlter = new Blueprint($longTable . '_alter', 'mysql');
$longAlter->index($longColumns);
// compileAlter emits the standalone CREATE INDEX; the table must exist first.
$createAlterTable = new Blueprint($longTable . '_alter', 'mysql');
$createAlterTable->id();
foreach ($longColumns as $col) {
    $createAlterTable->string($col);
}
runBlueprint($pdo, 'M20 probe: alter target table', $createAlterTable);
runBlueprint($pdo, 'M20 probe: long auto index (standalone CREATE INDEX)', $longAlter, true);

// Verify the capped names actually landed on the server and fit the limit.
$check = $pdo->prepare(
    'SELECT INDEX_NAME FROM information_schema.STATISTICS '
    . 'WHERE TABLE_SCHEMA = :db AND TABLE_NAME IN (:t1, :t2, :t3) AND INDEX_NAME LIKE :prefix'
);
$check->execute([
    'db' => $database,
    't1' => $longTable,
    't2' => $longTable . '_uq',
    't3' => $longTable . '_alter',
    'prefix' => 'idx_%',
]);
$names = $check->fetchAll(PDO::FETCH_COLUMN);
$overlong = array_filter($names, fn (string $n): bool => strlen($n) > Blueprint::MAX_INDEX_NAME_LENGTH);
if ($names === []) {
    fail('M20 probe: capped names present on server', 'No idx_* indexes found in information_schema.');
} elseif ($overlong !== []) {
    fail('M20 probe: capped names <= 64 bytes', 'Over-long names on server: ' . implode(', ', $overlong));
} else {
    pass('M20 probe: capped names present on server (' . count($names) . ' indexes, max '
        . max(array_map('strlen', $names)) . ' bytes)');
}

// ---------------------------------------------------------------------------
// Cleanup + verdict.
// ---------------------------------------------------------------------------
if ($keepDb) {
    out('  --keep-db: scratch database `' . $database . '` kept for inspection.');
} else {
    $server->exec("DROP DATABASE IF EXISTS `{$database}`");
    out('  scratch database `' . $database . '` dropped.');
}

out('');
$status = $failures > 0 ? 'FAIL' : 'PASS';
if ($failures > 0) {
    out("MySQL migration gate: FAIL ({$passed} passed, {$failures} failed)");
} else {
    out("MySQL migration gate: PASS ({$passed} checks, 0 failed) on MySQL {$version}");
}
writeEvidence($status);
exit($failures > 0 ? 1 : 0);
