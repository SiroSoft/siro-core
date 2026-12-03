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

        $appEnv = strtolower(trim((string) \Siro\Core\Env::get('APP_ENV', 'production')));
        // A secret counts as "existing" when the process env has one OR
        // the .env file already carries a real (non-placeholder)
        // JWT_SECRET line. Env::load() may not have run when the command
        // is constructed directly, so getenv() alone is not enough — but
        // a placeholder copied verbatim from .env.example is NOT a key:
        // a fresh project must still generate a real one.
        $envContent = (string) file_get_contents($envPath);
        $processSecret = \Siro\Core\Env::get('JWT_SECRET');
        $hasSecret = ($processSecret !== null && $processSecret !== ''
            && !$this->isPlaceholderSecret($processSecret))
            || $this->envFileHasRealSecret($envContent);

        if (!$force) {
            // P0-3: production still refuses without --force (rotating the
            // key invalidates every signed token). Outside production the
            // command is idempotent: a re-run (e.g. the README Quickstart
            // chain after the installer already generated a key) prints
            // "already exists" and exits 0 instead of killing the chain.
            if ($appEnv === 'production') {
                $this->write('  Refusing to rotate JWT_SECRET on an existing/production environment.');
                $this->write('  This would invalidate all signed tokens.');
                $this->write('  Run with --force to overwrite anyway: php siro key:generate --force');
                return 1;
            }
            if ($hasSecret) {
                $this->write('JWT_SECRET already exists, skipped.');
                return 0;
            }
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
        if (preg_match('/^JWT_SECRET=([^\r\n]*)/m', $content, $m) !== 1) {
            return false;
        }
        $value = trim($m[1], " \t\"'");
        if ($value === '' || $this->isPlaceholderSecret($value)) {
            return false;
        }
        $examplePath = $this->basePath . DIRECTORY_SEPARATOR . '.env.example';
        if (is_file($examplePath)) {
            $example = (string) file_get_contents($examplePath);
            if (preg_match('/^JWT_SECRET=([^\r\n]*)/m', $example, $m2) === 1) {
                $exampleValue = trim($m2[1], " \t\"'");
                if ($exampleValue !== '' && $value === $exampleValue) {
                    return false;
                }
            }
        }
        return true;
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
