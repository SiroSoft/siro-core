<?php

declare(strict_types=1);

namespace Siro\Core\Auth;

use RuntimeException;
use Siro\Core\Database;

/**
 * API Key authentication for external developers.
 *
 * Provides simple token-based auth without JWT complexity.
 * Keys are stored in database with metadata.
 *
 * ApiKey vs OAuth2 (v1.5.0): use ApiKey for trusted server-to-server calls
 * where one static key with a fixed scope set is enough. Use OAuth2
 * (`docs/OAUTH2.md`) when opening the API to third-party partners: it adds
 * the standard authorization_code (+PKCE), client_credentials and
 * refresh_token grants, per-client scopes, token expiry and revocation.
 * The two mechanisms coexist — existing ApiKey code is unchanged.
 *
 * Usage:
 *   $apiKey = new ApiKey();
 *   $apiKey->create('External Partner', 'read,write');
 *   $apiKey->validate($token);
 *   $apiKey->revoke($token);
 */
final class ApiKey
{
    private static string $table = 'api_keys';

    /**
     * Generate a new API key.
     *
     * Stores both SHA-256 (for fast lookup) and bcrypt (for verification).
     * SHA-256 is used for database indexing and lookup only — verification always
     * uses bcrypt. Future migration: consider replacing SHA-256 with a keyed hash
     * or removing it entirely once the index on token_bcrypt is optimized.
     *
     * @param string $name Human-readable name (e.g., "External Partner A")
     * @param string $scopes Comma-separated scopes: 'read', 'write', 'admin'
     * @param int|null $userId Associated user ID (0 for system-level)
     * @param int $expiresIn Days until expiration (0 = never)
     * @param string $plan Rate-limit plan tier (e.g. 'free', 'partner'); stored in
     *        the `plan` column and forwarded to ThrottleMiddleware via
     *        ApiKeyMiddleware. Empty falls back to 'free'.
     * @return array{token: string, name: string, scopes: string, created_at: string, expires_at: ?string, plan: string}
     */
    public static function create(
        string $name,
        string $scopes = 'read',
        ?int $userId = null,
        int $expiresIn = 0,
        string $plan = 'free'
    ): array {
        $token = self::generateToken();
        $hashedToken = hash('sha256', $token);
        $scopes = strtolower(trim($scopes));
        $plan = self::normalizePlan($plan);
        $createdAt = time();
        $expiresAt = $expiresIn > 0 ? $createdAt + ($expiresIn * 86400) : 0;

        $bcryptHash = password_hash($token, PASSWORD_DEFAULT);

        Database::execute(
            "INSERT INTO " . self::$table .
                " (name, token_hash, token_bcrypt, scopes, user_id, created_at, expires_at, last_used_at, plan)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
            [$name, $hashedToken, $bcryptHash, $scopes, $userId ?? 0, $createdAt, $expiresAt, null, $plan]
        );

        return [
            'token' => $token,
            'name' => $name,
            'scopes' => $scopes,
            'created_at' => date('Y-m-d H:i:s', $createdAt),
            'expires_at' => $expiresAt > 0 ? date('Y-m-d H:i:s', $expiresAt) : null,
            'plan' => $plan,
        ];
    }

    /**
     * Normalize a plan name: lowercase, trimmed, at most 50 characters.
     * Empty (or whitespace-only) plans fall back to 'free'.
     */
    public static function normalizePlan(string $plan): string
    {
        $plan = strtolower(trim($plan));
        if ($plan === '') {
            return 'free';
        }
        return substr($plan, 0, 50);
    }

    /**
     * Change the rate-limit plan of an existing key.
     *
     * @param string $token The raw token (never stored in plaintext)
     * @param string $plan New plan tier, normalized the same way as create()
     * @return bool True if a key was updated, false if the token was not found
     */
    public static function setPlan(string $token, string $plan): bool
    {
        $hashedToken = hash('sha256', $token);
        $affected = Database::execute(
            "UPDATE " . self::$table . " SET plan = ? WHERE token_hash = ?",
            [self::normalizePlan($plan), $hashedToken]
        );
        return $affected > 0;
    }

    /**
     * Validate an API key token.
     *
     * @return array<string, mixed>|null Returns key data if valid, null if invalid/expired
     */
    public static function validate(string $token): ?array
    {
        $hashedToken = hash('sha256', $token);
        $now = time();

        $rows = Database::select(
            "SELECT id, name, scopes, user_id, created_at, expires_at, plan FROM " . self::$table . "
             WHERE token_hash = ? LIMIT 1",
            [$hashedToken]
        );

        if (empty($rows)) {
            return null;
        }

        /** @var array<string, string|int|float|null> $key */
        $key = $rows[0];

        // Verify with bcrypt if available, auto-migrate legacy keys
        $storedBcrypt = (string) ($key['token_bcrypt'] ?? '');
        if ($storedBcrypt !== '') {
            if (!password_verify($token, $storedBcrypt)) {
                return null;
            }
        } else {
            // Legacy key (SHA256 only): upgrade to bcrypt on successful auth
            Database::execute(
                "UPDATE " . self::$table . " SET token_bcrypt = ? WHERE id = ?",
                [password_hash($token, PASSWORD_BCRYPT), $key['id']]
            );
        }

        $expiresAt = (int) ($key['expires_at'] ?? 0);

        if ($expiresAt > 0 && $expiresAt < $now) {
            return null;
        }

        Database::execute(
            "UPDATE " . self::$table . " SET last_used_at = ? WHERE id = ?",
            [$now, $key['id']]
        );

        return [
            'id' => (int) ($key['id'] ?? 0),
            'name' => (string) ($key['name'] ?? ''),
            'scopes' => (string) ($key['scopes'] ?? ''),
            'user_id' => (int) ($key['user_id'] ?? 0),
            'created_at' => (string) ($key['created_at'] ?? ''),
            'expires_at' => $expiresAt > 0 ? date('Y-m-d H:i:s', $expiresAt) : null,
            'plan' => (string) ($key['plan'] ?? 'free'),
        ];
    }

    /**
     * Revoke an API key.
     *
     * @param string $token The token to revoke
     * @return bool True if revoked, false if not found
     */
    public static function revoke(string $token): bool
    {
        $hashedToken = hash('sha256', $token);
        $affected = Database::execute(
            "DELETE FROM " . self::$table . " WHERE token_hash = ?",
            [$hashedToken]
        );
        return $affected > 0;
    }

    /**
     * Revoke all API keys for a user.
     *
     * @param int $userId
     * @return int Number of keys revoked
     */
    public static function revokeAllForUser(int $userId): int
    {
        return Database::execute(
            "DELETE FROM " . self::$table . " WHERE user_id = ?",
            [$userId]
        );
    }

    /**
     * List all API keys for a user (without exposing tokens).
     *
     * @param int|null $userId
     * @return array<int, array<string, mixed>>
     */
    public static function listForUser(?int $userId = null): array
    {
        $sql = "SELECT id, name, scopes, plan, created_at, expires_at, last_used_at FROM " . self::$table;
        $bindings = [];

        if ($userId !== null) {
            $sql .= " WHERE user_id = ?";
            $bindings[] = $userId;
        }

        $sql .= " ORDER BY created_at DESC";

        $rows = Database::select($sql, $bindings);
        $result = [];

        foreach ($rows as $row) {
            /** @var array<string, string|int|float|null> $row */
            $result[] = [
                'id' => (int) ($row['id'] ?? 0),
                'name' => (string) ($row['name'] ?? ''),
                'scopes' => (string) ($row['scopes'] ?? ''),
                'plan' => (string) ($row['plan'] ?? 'free'),
                'created_at' => (string) ($row['created_at'] ?? ''),
                'expires_at' => (string) ($row['expires_at'] ?? ''),
                'last_used_at' => (string) ($row['last_used_at'] ?? ''),
                'is_expired' => ((int) ($row['expires_at'] ?? 0) > 0 && (int) ($row['expires_at'] ?? 0) < time()),
            ];
        }

        return $result;
    }

    /**
     * Check if a key has a specific scope.
     *
     * @param string $token
     * @param string $scope 'read', 'write', or 'admin'
     * @return bool
     */
    public static function hasScope(string $token, string $scope): bool
    {
        $keyData = self::validate($token);

        if ($keyData === null) {
            return false;
        }

        /** @var array<string, string|int|float|bool|null> $keyData */
        $scopes = array_map('trim', explode(',', (string) ($keyData['scopes'] ?? '')));
        $scope = strtolower(trim($scope));

        if (in_array('admin', $scopes, true)) {
            return true;
        }

        return in_array($scope, $scopes, true);
    }

    /**
     * Create the api_keys table.
     *
     * Idempotent: safe to run on a table created before the `plan` column
     * existed — the missing column is added in place (same effect as the
     * `2026_12_03_130000_add_plan_to_api_keys` migration, which is the
     * `php siro migrate` path for existing installs).
     */
    public static function createTable(): void
    {
        $driverAttr = Database::connection()->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $driver = is_string($driverAttr) ? $driverAttr : 'sqlite';

        if ($driver === 'pgsql') {
            Database::execute("
                CREATE TABLE IF NOT EXISTS " . self::$table . " (
                    id SERIAL PRIMARY KEY,
                    name VARCHAR(255) NOT NULL,
                    token_hash VARCHAR(64) UNIQUE NOT NULL,
                    token_bcrypt VARCHAR(255) DEFAULT NULL,
                    scopes VARCHAR(100) NOT NULL DEFAULT 'read',
                    plan VARCHAR(50) NOT NULL DEFAULT 'free',
                    user_id INTEGER DEFAULT 0,
                    created_at INTEGER NOT NULL,
                    expires_at INTEGER DEFAULT 0,
                    last_used_at INTEGER
                )
            ");
        } elseif ($driver === 'mysql') {
            Database::execute("
                CREATE TABLE IF NOT EXISTS " . self::$table . " (
                    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                    name VARCHAR(255) NOT NULL,
                    token_hash VARCHAR(64) UNIQUE NOT NULL,
                    token_bcrypt VARCHAR(255) DEFAULT NULL,
                    scopes VARCHAR(100) NOT NULL DEFAULT 'read',
                    plan VARCHAR(50) NOT NULL DEFAULT 'free',
                    user_id INT DEFAULT 0,
                    created_at INT NOT NULL,
                    expires_at INT DEFAULT 0,
                    last_used_at INT,
                    INDEX idx_api_keys_token_hash (token_hash)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
            ");
        } else {
            Database::execute("
                CREATE TABLE IF NOT EXISTS " . self::$table . " (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    name VARCHAR(255) NOT NULL,
                    token_hash VARCHAR(64) UNIQUE NOT NULL,
                    token_bcrypt VARCHAR(255) DEFAULT NULL,
                    scopes VARCHAR(100) NOT NULL DEFAULT 'read',
                    plan VARCHAR(50) NOT NULL DEFAULT 'free',
                    user_id INTEGER DEFAULT 0,
                    created_at INTEGER NOT NULL,
                    expires_at INTEGER DEFAULT 0,
                    last_used_at INTEGER
                )
            ");
        }

        self::ensurePlanColumn($driver);
    }

    /**
     * Add the `plan` column to a pre-existing api_keys table that was
     * created before the column existed (no-op when it is already there).
     */
    private static function ensurePlanColumn(string $driver): void
    {
        if ($driver === 'sqlite') {
            $columns = Database::select("PRAGMA table_info(" . self::$table . ")");
            foreach ($columns as $column) {
                if (($column['name'] ?? null) === 'plan') {
                    return;
                }
            }
        } elseif ($driver === 'mysql') {
            $rows = Database::select(
                "SELECT COUNT(*) AS c FROM information_schema.columns
                 WHERE table_schema = DATABASE() AND table_name = ? AND column_name = 'plan'",
                [self::$table]
            );
            if (is_numeric($rows[0]['c'] ?? null) && (int) $rows[0]['c'] > 0) {
                return;
            }
        } else {
            $rows = Database::select(
                "SELECT COUNT(*) AS c FROM information_schema.columns
                 WHERE table_schema = current_schema() AND table_name = ? AND column_name = 'plan'",
                [self::$table]
            );
            if (is_numeric($rows[0]['c'] ?? null) && (int) $rows[0]['c'] > 0) {
                return;
            }
        }

        Database::execute(
            "ALTER TABLE " . self::$table . " ADD COLUMN plan VARCHAR(50) NOT NULL DEFAULT 'free'"
        );
    }

    private static function generateToken(): string
    {
        return bin2hex(random_bytes(16)) . '-' . bin2hex(random_bytes(16));
    }
}
