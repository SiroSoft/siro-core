<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

final class KeyGenerateCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport;

    public function __construct(private readonly string $basePath)
    {
    }

    /**
 * Generate a secure JWT secret.
 *
 * Creates a random 64-character hex string and writes it
 * to the JWT_SECRET key in .env.
 *
 * @package Siro\Core\Commands
 * @param array<int, string> $args
 */
    public function run(array $args): int
    {
        $force = in_array('--force', $args, true);

        $envPath = $this->basePath . DIRECTORY_SEPARATOR . '.env';
        if (!is_file($envPath)) {
            $examplePath = $this->basePath . DIRECTORY_SEPARATOR . '.env.example';
            if (is_file($examplePath)) {
                copy($examplePath, $envPath);
                $this->write('Created .env from .env.example');
            } else {
                $this->write('Cannot generate key: .env and .env.example not found.');
                return 1;
            }
        }

        $envContent = (string) file_get_contents($envPath);

        // #136: on a fresh app the CLI bootstrap ran BEFORE this command
        // copied .env.example to .env, so APP_ENV is usually unset in the
        // process env. Defaulting that to "production" made the very
        // first key:generate refuse. Read APP_ENV from the .env file
        // itself when the process env does not define it; only a truly
        // unknown environment defaults to production.
        $appEnv = \Siro\Core\Env::get('APP_ENV');
        if ($appEnv === null || trim($appEnv) === '') {
            $appEnv = $this->envFileValue($envContent, 'APP_ENV') ?? 'production';
        }
        $appEnv = strtolower(trim($appEnv));

        // A secret counts as "existing" when the process env has a real
        // one OR the .env file already carries a real (non-placeholder)
        // JWT_SECRET line. Env::load() may not have run when the command
        // is constructed directly, so getenv() alone is not enough — but
        // a placeholder copied verbatim from .env.example is NOT a key:
        // a fresh project must still generate a real one. That holds for
        // the process-env copy too: when the bootstrap loaded the freshly
        // copied example, the process secret IS the example value.
        $processSecret = \Siro\Core\Env::get('JWT_SECRET');
        $hasSecret = ($processSecret !== null && $processSecret !== ''
            && !$this->isPlaceholderSecret($processSecret)
            && !$this->isExampleSecret($processSecret))
            || $this->envFileHasRealSecret($envContent);

        if (!$force && $hasSecret) {
            // P0-3/#136: only an EXISTING real secret is protected.
            // Production refuses to rotate it without --force (rotating
            // invalidates every signed token); outside production the
            // command is idempotent: a re-run (e.g. the README Quickstart
            // chain after the installer already generated a key) prints
            // "already exists" and exits 0 instead of killing the chain.
            // With no real secret yet (fresh app, example placeholder)
            // generation proceeds in every environment — there is
            // nothing to invalidate.
            if ($appEnv === 'production') {
                $this->write('  Refusing to rotate JWT_SECRET on an existing/production environment.');
                $this->write('  This would invalidate all signed tokens.');
                $this->write('  Run with --force to overwrite anyway: php siro key:generate --force');
                return 1;
            }
            $this->write('JWT_SECRET already exists, skipped.');
            return 0;
        }

        $secret = bin2hex(random_bytes(32));
        $content = $envContent;

        if (preg_match('/^JWT_SECRET=.*/m', $content) === 1) {
            $content = (string) preg_replace('/^JWT_SECRET=.*/m', 'JWT_SECRET=' . $secret, $content);
        } else {
            $content = rtrim($content) . PHP_EOL . 'JWT_SECRET=' . $secret . PHP_EOL;
        }

        $written = @file_put_contents($envPath, $content);
        if ($written === false) {
            $this->write('  Error: could not write JWT_SECRET to ' . $envPath);
            return 1;
        }
        $this->write('JWT_SECRET generated successfully.');

        return 0;
    }

    /**
     * True when the .env content carries a real JWT_SECRET value.
     * Empty values and placeholders do not count: a value identical to
     * the one in .env.example, or one containing a placeholder word, is
     * a template filler, not a generated key.
     */
    private function envFileHasRealSecret(string $content): bool
    {
        $value = $this->envFileValue($content, 'JWT_SECRET');
        if ($value === null || $value === '' || $this->isPlaceholderSecret($value)) {
            return false;
        }
        return !$this->isExampleSecret($value);
    }

    /**
     * True when $value is exactly the JWT_SECRET shipped in
     * .env.example (inline comment stripped). The example secret is
     * public knowledge, so it never counts as an existing key —
     * wherever it was read from (.env file or process env).
     */
    private function isExampleSecret(string $value): bool
    {
        $examplePath = $this->basePath . DIRECTORY_SEPARATOR . '.env.example';
        if (!is_file($examplePath)) {
            return false;
        }
        $exampleValue = $this->envFileValue((string) file_get_contents($examplePath), 'JWT_SECRET');
        return $exampleValue !== null && $exampleValue !== '' && $value === $exampleValue;
    }

    /**
     * Read one KEY=value from raw .env content the way Env::load()
     * would: an inline comment (a '#' at the start or preceded by
     * whitespace, outside quotes) is stripped and surrounding quotes
     * are removed. Returns null when the key is absent.
     */
    private function envFileValue(string $content, string $key): ?string
    {
        if (preg_match('/^' . preg_quote($key, '/') . '=([^\r\n]*)/m', $content, $m) !== 1) {
            return null;
        }
        $value = trim($m[1]);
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
        return trim($value, " \t\"'");
    }

    private function isPlaceholderSecret(string $value): bool
    {
        // The shipped .env.example placeholder is
        // "change-this-to-a-32-char-random-string" — "change-this" (and
        // "random-string") must match, or a fresh project copied from the
        // example is wrongly treated as already having a key (P0-3).
        $pattern = '/your[-_]?secret|your[-_]?jwt|change[-_ ]?(me|this)'
            . '|replace[-_ ]?(me|this)|example|placeholder|todo|xxx|random-string/i';

        return preg_match($pattern, $value) === 1;
    }
}
