<?php

declare(strict_types=1);

namespace Siro\Core;

/**
 * Env — Environment loader với priority chain 5 tầng.
 *
 * Siro là framework PHP duy nhất có priority chain đầy đủ:
 *   1. .env.siro          → Framework defaults (bundled, always available)
 *   2. .env               → Server/CI defaults (committed)
 *   3. .env.{APP_ENV}     → Environment-specific (e.g. .env.prod, .env.dev)
 *   4. .env.local         → Local overrides (gitignored)
 *   5. .env.{APP_ENV}.local → Env-specific local (gitignored)
 *
 * File sau ghi đè file trước. Fresh clone chạy ngay nhờ .env.siro.
 * Biến hỗ trợ interpolation: ${VAR} hoặc $VAR.
 *
 * @package Siro\Core
 */
final class Env
{
    private static bool $loaded = false;
    private static string $cachedFile = '';

    /**
     * Keys present in the real server environment when the current load()
     * started (M18). `.env` files never overwrite these. `null` outside a
     * load() (parseEnvFile is only ever called from load()).
     *
     * @var array<int, string>|null
     */
    private static ?array $realEnvKeys = null;

    /**
     * Keys Env itself has written (via `.env` files or cache restore).
     * These are never mistaken for "real env" on a later load(), so a
     * reset() + reload with a different `.env` still takes the new values.
     * Survives reset() deliberately — see snapshotRealEnvKeys().
     *
     * @var array<string, true>
     */
    private static array $managedKeys = [];

    private const SENSITIVE_KEYS = [
        'APP_KEY',
        'JWT_SECRET',
        'JWT_PREVIOUS_SECRET',
        'JWT_PRIVATE_KEY',
        'JWT_PUBLIC_KEY',
        'JWT_KEY_VERSION',
        'MAIL_PASSWORD',
        'MAIL_USERNAME',
        'REDIS_PASSWORD',
        'DB_PASSWORD',
        'DB_DATABASE',
        'DB_USERNAME',
        'STORAGE_S3_KEY',
        'STORAGE_S3_SECRET',
        'AWS_ACCESS_KEY_ID',
        'AWS_SECRET_ACCESS_KEY',
        'ENCRYPTION_KEY',
        'HASH_KEY',
        'API_KEY',
        'API_SECRET',
        'OAUTH_TOKEN',
        'OAUTH_SECRET',
        'STRIPE_KEY',
        'STRIPE_SECRET',
        'RECAPTCHA_SECRET',
        'SENDGRID_API_KEY',
        'MAILGUN_API_KEY',
        'TWILIO_AUTH_TOKEN',
        'PUSHER_APP_SECRET',
        'NEXMO_API_SECRET',
        'WEBHOOK_SECRET',
        'DEPLOY_KEY',
        'DEPLOY_SECRET',
        'SSH_PRIVATE_KEY',
        'SSH_PUBLIC_KEY',
        'PASSWORD',
        'SECRET',
        'TOKEN',
        'CREDENTIALS',
        'PRIVATE_KEY',
    ];

    /** Priority-ordered env files (highest last) */
    private const ENV_PRIORITY = [
        'siro',       // .env.siro — framework defaults
        '',           // .env — server defaults
        '{env}',      // .env.{APP_ENV} — env-specific
        'local',      // .env.local — local overrides
        '{env}.local', // .env.{APP_ENV}.local — env-specific local
    ];

    public static function load(string $filePath): void
    {
        if (self::$loaded) {
            return;
        }

        // M18: snapshot the real server environment BEFORE any .env file
        // is parsed. Keys in this snapshot are never overwritten by .env
        // files (see parseEnvFile()). Keys Env itself wrote during an
        // earlier load() are excluded via $managedKeys, so the priority
        // chain (later files override earlier ones) and reset()+reload
        // keep working: only genuinely external keys are protected.
        self::$realEnvKeys = self::snapshotRealEnvKeys();

        $baseDir = dirname($filePath);
        $appEnv = trim((string) self::get('APP_ENV', ''));

        // Load .env.siro from framework root first (always available)
        $frameworkSiro = dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env.siro';
        if (is_file($frameworkSiro)) {
            self::parseEnvFile($frameworkSiro);
        }

        // Check cache (based on .env mtime if exists)
        $mainFile = $filePath;
        if (is_file($mainFile)) {
            self::$cachedFile = $baseDir . DIRECTORY_SEPARATOR
                . 'storage' . DIRECTORY_SEPARATOR . 'framework' . DIRECTORY_SEPARATOR . 'env.php';
            $useCache = false;
            if (is_file(self::$cachedFile)) {
                $cacheMtime = filemtime(self::$cachedFile);
                $envMtime = filemtime($mainFile);
                $useCache = $cacheMtime !== false && $envMtime !== false && $cacheMtime >= $envMtime;
            }
            // $useCache is only true when the cache file existed (checked above).
            if ($useCache) {
                $raw = substr((string) file_get_contents(self::$cachedFile), strlen('<?php exit; ?>'));
                $cached = null;
                // APP_KEY is excluded from cache (SENSITIVE_KEYS), so read directly from .env
                $appKey = self::readKeyFromEnvFile($mainFile, 'APP_KEY');
                if ($appKey !== '' && strlen($appKey) >= 16 && class_exists(\Siro\Core\Encrypter::class)) {
                    try {
                        $decrypted = \Siro\Core\Encrypter::decrypt($raw, $appKey);
                        $cached = json_decode($decrypted, true);
                    } catch (\Throwable) {
                        $cached = null;
                    }
                } elseif ($appKey === '' || strlen($appKey) < 16) {
                    throw new \RuntimeException('APP_KEY is required (min 16 chars) for env cache integrity. Set a ' .
                        'strong APP_KEY in .env.');
                } else {
                    $cached = null;
                }
                if (is_array($cached)) {
                    foreach ($cached as $key => $value) {
                        $strKey = (string) $key;
                        // M18: a cached value never overwrites real env.
                        if (self::$realEnvKeys !== null && in_array($strKey, self::$realEnvKeys, true)) {
                            continue;
                        }
                        $strValue = is_scalar($value) ? (string) $value : '';
                        $_ENV[$strKey] = $strValue;
                        $_SERVER[$strKey] = $strValue;
                        putenv($strKey . '=' . $strValue);
                        self::$managedKeys[$strKey] = true;
                    }
                    // Re-parse .env for sensitive keys excluded from cache
                    self::parseEnvFile($mainFile);
                    self::$loaded = true;
                    return;
                }
            }
        }

        // === Priority chain: load each file, later files override earlier ones ===
        $loadedAny = false;
        foreach (self::ENV_PRIORITY as $suffix) {
            $resolved = str_replace('{env}', $appEnv, $suffix);
            $envFile = $resolved === ''
                ? $filePath
                : $baseDir . DIRECTORY_SEPARATOR . '.env.' . $resolved;

            if (is_file($envFile)) {
                self::parseEnvFile($envFile);
                $loadedAny = true;
            }
        }

        self::$loaded = true;

        // Missing env files are valid for library consumers and diagnostics.
        // Commands that require configuration report that requirement directly.
    }

    /**
     * Parse a .env file: supports quotes, comments, variable interpolation.
     *
     * Interpolation: APP_KEY=${BASE_KEY}_suffix hoặc $BASE_KEY
     */
    private static function parseEnvFile(string $filePath): void
    {
        $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }

            $key = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1));

            if ($key === '') {
                continue;
            }

            // M18: real server env wins — a .env file never overwrites a
            // key that was already set in the real environment when
            // load() started. Keys set by an earlier .env file in the
            // same priority chain are NOT in $realEnvKeys, so later files
            // still override earlier ones.
            if (self::$realEnvKeys !== null && in_array($key, self::$realEnvKeys, true)) {
                continue;
            }

            // Strip inline comments: a '#' that starts the value or is preceded by
            // whitespace begins a comment, unless it appears inside quotes.
            // This keeps values like "pass#word" or "a#b" intact while supporting
            // the common "KEY=value # explanation" documentation style.
            if ($value !== '' && str_contains($value, '#')) {
                $inSingle = false;
                $inDouble = false;
                $length = strlen($value);
                for ($i = 0; $i < $length; $i++) {
                    $char = $value[$i];
                    if ($char === "'" && !$inDouble) {
                        $inSingle = !$inSingle;
                    } elseif ($char === '"' && !$inSingle) {
                        $inDouble = !$inDouble;
                    } elseif (
                        $char === '#' && !$inSingle && !$inDouble
                        && ($i === 0 || $value[$i - 1] === ' ' || $value[$i - 1] === "\t")
                    ) {
                        $value = trim(substr($value, 0, $i));
                        break;
                    }
                }
            }

            $useInterpolation = true;
            if (
                (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
                (str_starts_with($value, "'") && str_ends_with($value, "'"))
            ) {
                $quote = $value[0];
                $value = substr($value, 1, -1);
                if ($quote === "'") {
                    $useInterpolation = false;
                }
            }

            if ($useInterpolation) {
                $value = (string) preg_replace_callback(
                    '/\$\{([^}]+)\}|\$([a-zA-Z_][a-zA-Z0-9_]*)/',
                    function (array $m): string {
                        $name = $m[1] !== '' ? $m[1] : $m[2];
                        $envVal = $_ENV[$name] ?? null;
                        return is_scalar($envVal) ? (string) $envVal : '';
                    },
                    $value
                );
            }

            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
            putenv(sprintf('%s=%s', $key, $value));
            self::$managedKeys[$key] = true;
        }
    }

    /**
     * Keys present in the real server environment right now, minus the
     * keys Env itself wrote during an earlier load() ($managedKeys).
     *
     * `getenv()` (no argument) is the source of truth for the process
     * environment: under CLI `$_ENV` is empty unless `variables_order`
     * includes `E`, while `getenv()` always sees `putenv()` values.
     * `$_ENV`/`$_SERVER` are merged in for SAPIs that populate them.
     *
     * @return array<int, string>
     */
    private static function snapshotRealEnvKeys(): array
    {
        // getenv() with no argument returns the full environment array.
        $keys = array_keys(getenv());
        $keys = array_merge($keys, array_keys($_ENV), array_keys($_SERVER));
        $keys = array_values(array_unique($keys));
        return array_values(array_filter(
            $keys,
            static fn (string $key): bool => !isset(self::$managedKeys[$key])
        ));
    }

    /**
     * Write the env cache.
     *
     * NOTE (R3C-N8): `$envFilePath` is the `.env` FILE, not the cache
     * file. The cache is written to `dirname($envFilePath)/storage/
     * framework/env.php` — the same location `Env::load()` reads it
     * from. Both callers (`EnvCacheCommand`, `OptimizeCommand`) pass the
     * `.env` path and report "storage/framework/env.php"; writing to the
     * argument itself would overwrite the project's `.env`, so the
     * derived location is the contract, not an accident.
     *
     * Sensitive keys are never cached (L12): any key matching `*_URL`,
     * `*PASSWORD*`, `*SECRET*`, `*TOKEN*` or `*KEY*` (plus the exact
     * `SENSITIVE_KEYS` list) is excluded from the cache entirely — its
     * value is re-read from `.env` on load. If `APP_KEY` is missing or
     * shorter than 16 chars the cache is REFUSED (RuntimeException)
     * instead of being written in plaintext.
     */
    public static function cache(string $envFilePath): bool
    {
        // The encryption key must be the one load() will use to decrypt:
        // APP_KEY read from the .env file itself, falling back to the
        // environment when the file has none.
        $appKey = self::readKeyFromEnvFile($envFilePath, 'APP_KEY');
        if ($appKey === '') {
            $appKey = (string) self::get('APP_KEY', '');
        }
        if (strlen($appKey) < 16) {
            throw new \RuntimeException('Refusing to write env cache: APP_KEY is missing or shorter than 16 chars. ' .
                'Env cache integrity requires APP_KEY (min 16 chars) in .env.');
        }
        if (!class_exists(\Siro\Core\Encrypter::class)) {
            throw new \RuntimeException('Refusing to write env cache: Encrypter is unavailable, ' .
                'the cache cannot be encrypted.');
        }

        $cacheDir = dirname($envFilePath) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'framework';
        if (!is_dir($cacheDir)) {
            mkdir($cacheDir, 0775, true);
        }

        $data = [];
        foreach ($_ENV as $key => $value) {
            if (!self::isSensitiveKey((string) $key)) {
                $data[$key] = $value;
            }
        }

        $payload = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($payload === false) {
            return false;
        }

        $payload = \Siro\Core\Encrypter::encrypt($payload, $appKey);

        $content = '<?php exit; ?>' . $payload . PHP_EOL;
        $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . 'env.php';
        return file_put_contents($cacheFile, $content) !== false;
    }

    /**
     * Whether a key must never be written to the (plaintext-readable) env
     * cache (L12). Exact `SENSITIVE_KEYS` matches plus pattern matches:
     * `*_URL`, `*PASSWORD*`, `*SECRET*`, `*TOKEN*`, `*KEY*`
     * (case-insensitive — the old exact-match-only filter leaked
     * `DATABASE_URL` and friends in plaintext).
     */
    private static function isSensitiveKey(string $key): bool
    {
        if (in_array($key, self::SENSITIVE_KEYS, true)) {
            return true;
        }
        $upper = strtoupper($key);
        if (str_ends_with($upper, '_URL')) {
            return true;
        }
        return str_contains($upper, 'PASSWORD')
            || str_contains($upper, 'SECRET')
            || str_contains($upper, 'TOKEN')
            || str_contains($upper, 'KEY');
    }

    public static function clearCache(string $basePath): void
    {
        $cacheFile = $basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'framework' .
            DIRECTORY_SEPARATOR . 'env.php';
        if (is_file($cacheFile)) {
            unlink($cacheFile);
        }
    }

    public static function reset(): void
    {
        self::$loaded = false;
        self::$cachedFile = '';
        self::$realEnvKeys = null;
        // $managedKeys deliberately survives reset(): keys Env wrote during
        // an earlier load() must not be mistaken for real env on reload.
    }

    public static function isLoaded(): bool
    {
        return self::$loaded;
    }

    private static function readKeyFromEnvFile(string $envPath, string $key): string
    {
        $lines = is_file($envPath) ? @file($envPath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
        if ($lines === false) {
            return '';
        }
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $pos = strpos($line, '=');
            if ($pos === false) {
                continue;
            }
            $k = trim(substr($line, 0, $pos));
            if ($k === $key) {
                return trim(substr($line, $pos + 1));
            }
        }
        return '';
    }

    public static function get(string $key, ?string $default = null): ?string
    {
        if (array_key_exists($key, $_ENV)) {
            $val = $_ENV[$key];
            return is_scalar($val) ? (string) $val : $default;
        }

        $value = getenv($key);
        if ($value !== false) {
            return $value;
        }

        return $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }
}
