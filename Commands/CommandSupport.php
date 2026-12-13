<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

/**
 * Shared CLI helper methods for commands.
 *
 * Provides write(), ask(), table(), confirmOverwrite(), studly(),
 * and singular() utilities used by all *Command classes.
 *
 * @package Siro\Core\Commands
 */
trait CommandSupport
{
    private static ?bool $supportsColor = null;

    /**
     * PHP words that cannot be used as a class name (case-insensitive).
     * Verified empirically with `php -l` on PHP 8.4.28: every word here makes
     * `final class <Word> {}` a parse error. `enum` is deliberately absent:
     * `final class Enum {}` lints clean on this PHP version.
     *
     * @var array<int, string>
     */
    private const RESERVED_PHP_CLASS_NAMES = [
        '__halt_compiler', 'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch', 'class',
        'clone', 'const', 'continue', 'declare', 'default', 'die', 'do', 'echo', 'else', 'elseif', 'empty',
        'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile', 'eval', 'exit', 'extends',
        'final', 'finally', 'fn', 'for', 'foreach', 'function', 'global', 'goto', 'if', 'implements',
        'include', 'include_once', 'instanceof', 'insteadof', 'interface', 'isset', 'list', 'match',
        'namespace', 'never', 'new', 'or', 'print', 'private', 'protected', 'public', 'readonly',
        'require', 'require_once', 'return', 'static', 'switch', 'throw', 'trait', 'try', 'unset', 'use',
        'var', 'while', 'xor', 'yield', 'int', 'float', 'bool', 'string', 'true', 'false', 'null', 'void',
        'iterable', 'object', 'mixed', 'parent', 'self',
    ];

    /**
     * Validate a generated class name before a `make:*` generator writes it.
     *
     * Audit #3 R1C-C7: digit-leading names (`make:model 123` / `9lives`) were
     * accepted and produced unparseable PHP (`final class 123`) while the
     * command still reported success. Every generator must call this on the
     * FINAL class name (after any suffix is appended) before writing a file.
     *
     * @return bool true when the name is usable; false after printing a clear
     *   error (the caller must then return 1 without writing anything).
     */
    protected function requireValidClassName(string $className, string $kind, string $example): bool
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $className) !== 1) {
            $this->write(
                "Invalid {$kind} name '{$className}': a class name must start with a letter or underscore"
                . ' and contain only letters, digits and underscores.'
            );
            $this->write("  Example: {$example}");
            return false;
        }
        if (in_array(strtolower($className), self::RESERVED_PHP_CLASS_NAMES, true)) {
            $this->write(
                "Invalid {$kind} name '{$className}': '{$className}' is a reserved PHP word"
                . ' and cannot be used as a class name.'
            );
            $this->write("  Example: {$example}");
            return false;
        }
        return true;
    }

    private function hasColor(): bool
    {
        if (self::$supportsColor !== null) {
            return self::$supportsColor;
        }
        // Detect if terminal supports ANSI color
        $rawTerm = $_SERVER['TERM'] ?? '';
        $term = is_string($rawTerm) ? $rawTerm : '';
        $wtSession = getenv('WT_SESSION');
        if (PHP_OS_FAMILY === 'Windows') {
            self::$supportsColor = str_contains($term, 'xterm') || (is_string($wtSession) && $wtSession !== '');
        } else {
            self::$supportsColor = $term !== '' && $term !== 'dumb';
        }
        return self::$supportsColor;
    }

    private function colorize(string $text, string $color): string
    {
        if (!$this->hasColor()) {
            return $text;
        }
        $colors = [
            'red' => "\033[31m",
            'green' => "\033[32m",
            'yellow' => "\033[33m",
            'blue' => "\033[34m",
            'magenta' => "\033[35m",
            'cyan' => "\033[36m",
            'bold' => "\033[1m",
            'reset' => "\033[0m",
        ];
        $code = $colors[$color] ?? '';
        return $code . $text . $colors['reset'];
    }

    protected function write(string $line): void
    {
        echo $line . PHP_EOL;
    }

    protected function info(string $message): void
    {
        $this->write('  ' . $this->colorize($message, 'blue'));
    }

    protected function success(string $message): void
    {
        $this->write($this->colorize('✓ ', 'green') . $this->colorize($message, 'green'));
    }

    protected function error(string $message): void
    {
        $this->write($this->colorize('✗ ', 'red') . $this->colorize($message, 'red'));
    }

    protected function warn(string $message): void
    {
        $this->write($this->colorize('⚠ ', 'yellow') . $this->colorize($message, 'yellow'));
    }

    protected function highlight(string $message): void
    {
        $this->write($this->colorize($message, 'bold'));
    }

    protected function comment(string $message): void
    {
        $this->write('# ' . $message);
    }

    /**
     * @param array<int, string> $headers
     * @param array<int, array<int, string>> $rows
     */
    protected function table(array $headers, array $rows): void
    {
        if ($headers === [] || $rows === []) {
            return;
        }

        /** @var array<int, int> $widths */
        $widths = [];
        foreach ($headers as $i => $header) {
            $widths[$i] = strlen($header);
            foreach ($rows as $row) {
                $len = strlen((string) ($row[$i] ?? ''));
                if ($len > $widths[$i]) {
                    $widths[$i] = $len;
                }
            }
        }

        // Header separator
        $separator = '+' . implode('+', array_map(fn (int $w): string => str_repeat('-', $w + 2), $widths)) . '+';

        // Print header
        $this->write($separator);
        $this->write('| ' . implode(' | ', array_map(
            fn (int $i, string $h): string => str_pad($h, $widths[$i]),
            array_keys($headers),
            $headers
        )) . ' |');
        $this->write($separator);

        // Print rows
        foreach ($rows as $row) {
            $this->write('| ' . implode(' | ', array_map(
                fn (int $i, string $val): string => str_pad((string) $val, $widths[$i]),
                array_keys($row),
                $row
            )) . ' |');
        }

        $this->write($separator);
    }

    protected function ask(string $question): string
    {
        if (function_exists('readline')) {
            $value = readline($question);
            return is_string($value) ? trim($value) : '';
        }

        echo $question;
        $value = fgets(STDIN);
        return is_string($value) ? trim($value) : '';
    }

    protected function confirmOverwrite(string $basePath, string $path): bool
    {
        $relative = str_replace($basePath . DIRECTORY_SEPARATOR, '', $path);
        $answer = $this->ask('File ' . $relative . ' already exists. Overwrite? (y/N): ');
        return in_array(strtolower($answer), ['y', 'yes'], true);
    }

    protected function studly(string $value): string
    {
        // Strip characters that are invalid in PHP identifiers (keeps ASCII letters,
        // digits, - and _ as word separators; removes everything else incl. Unicode).
        $value = preg_replace('/[^A-Za-z0-9\-_ ]+/', '', $value) ?? '';
        $value = str_replace(['-', '_'], ' ', trim($value));
        $words = explode(' ', $value);
        $words = array_map(fn(string $w): string => $w === '' ? '' : ucfirst($w), $words);
        return implode('', $words);
    }

    protected function singular(string $value): string
    {
        if (str_ends_with($value, 'ies')) {
            return substr($value, 0, -3) . 'y';
        }

        if (str_ends_with($value, 's') && strlen($value) > 1) {
            return substr($value, 0, -1);
        }

        return $value;
    }

    protected function plural(string $value): string
    {
        // If already ends with 's' (likely already plural), keep as-is
        if (str_ends_with($value, 's')) {
            return $value;
        }

        // Words ending in 'sh', 'ch', 'x', 'z', 'ss' need 'es'
        if (
            str_ends_with($value, 'sh') || str_ends_with($value, 'ch') ||
            str_ends_with($value, 'x') || str_ends_with($value, 'z') ||
            str_ends_with($value, 'ss')
        ) {
            return $value . 'es';
        }

        // Words ending in consonant + 'y' -> 'ies'
        if (str_ends_with($value, 'y')) {
            return substr($value, 0, -1) . 'ies';
        }

        // Default: add 's'
        return $value . 's';
    }

    /**
     * Safely convert a mixed value to string (satisfies PHPStan level=max).
     * @param mixed $value
     */
    protected function safeStr(mixed $value, string $default = ''): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_numeric($value) || is_bool($value)) {
            return (string) $value;
        }
        return $default;
    }

    /**
     * Recursively find all trace JSON files in the traces directory.
     * Handles nested structure: traces/YYYY/MM/DD/{hash_prefix}/*.json
     *
     * @return array<int, string>
     */
    protected function findTraceFiles(string $tracesDir): array
    {
        if (!is_dir($tracesDir)) {
            return [];
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($tracesDir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            if ($entry->isFile() && $entry->getExtension() === 'json') {
                $files[] = $entry->getPathname();
            }
        }
        return $files;
    }

    /**
     * Find the N most-recent trace files without materializing the full list.
     * Keeps memory bounded and avoids sorting thousands of entries for "latest".
     *
     * @return array<int, string> newest-first trace file paths (max $limit entries)
     */
    protected function findRecentTraceFiles(string $tracesDir, int $limit): array
    {
        if (!is_dir($tracesDir) || $limit <= 0) {
            return [];
        }
        /** @var array<string, int> $files path => mtime */
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($tracesDir, \RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $entry) {
            /** @var \SplFileInfo $entry */
            if (!$entry->isFile() || $entry->getExtension() !== 'json') {
                continue;
            }
            $path = $entry->getPathname();
            $mtime = $entry->getMTime();
            if ($mtime === false) {
                $mtime = 0;
            }
            if (count($files) < $limit) {
                $files[$path] = $mtime;
                continue;
            }
            // Replace the oldest kept entry if this one is newer.
            $oldestPath = null;
            $minMtime = PHP_INT_MAX;
            foreach ($files as $p => $mt) {
                if ($mt < $minMtime) {
                    $minMtime = $mt;
                    $oldestPath = $p;
                }
            }
            if ($oldestPath !== null && $mtime > $minMtime) {
                unset($files[$oldestPath]);
                $files[$path] = $mtime;
            }
        }
        arsort($files);
        return array_keys($files);
    }

    /**
     * Find a trace file by trace ID in the nested traces directory.
     *
     * @return string|null Absolute path to the trace file, or null if not found.
     */
    protected function findTraceById(string $tracesDir, string $traceId): ?string
    {
        $datePath = date('Y') . DIRECTORY_SEPARATOR . date('m') . DIRECTORY_SEPARATOR . date('d');
        $candidates = [
            $tracesDir . DIRECTORY_SEPARATOR . $traceId . '.json',
            $tracesDir . DIRECTORY_SEPARATOR . $datePath . DIRECTORY_SEPARATOR . '*' . DIRECTORY_SEPARATOR . $traceId .
                '.json',
        ];
        foreach ($candidates as $pattern) {
            if (str_contains($pattern, '*')) {
                $matches = glob($pattern) ?: [];
                if ($matches !== []) {
                    return $matches[0];
                }
            } elseif (is_file($pattern)) {
                return $pattern;
            }
        }
        // Full recursive search as fallback
        foreach ($this->findTraceFiles($tracesDir) as $file) {
            if (basename($file, '.json') === $traceId) {
                return $file;
            }
        }
        return null;
    }

    /**
     * Sort trace files newest-first by the request time recorded inside
     * each trace. filemtime() has 1-second resolution: several requests
     * in the same second tied and "latest trace" (why / api:why /
     * log:trace) picked an arbitrary one (UAT 2026-12-13). New traces
     * carry timestamp_us (microseconds); older traces fall back to the
     * timestamp field, then mtime, then filename for determinism.
     *
     * @param array<int, string> $files
     * @return array<int, string>
     */
    protected function sortTracesNewestFirst(array $files): array
    {
        $keys = [];
        foreach ($files as $file) {
            $keys[$file] = self::traceRecencyKey($file);
        }
        usort($files, static function (string $a, string $b) use ($keys): int {
            if ($keys[$a] !== $keys[$b]) {
                return $keys[$b] <=> $keys[$a];
            }
            $ma = filemtime($a);
            $mb = filemtime($b);
            $ma = $ma === false ? 0 : $ma;
            $mb = $mb === false ? 0 : $mb;
            if ($ma !== $mb) {
                return $mb <=> $ma;
            }
            return strcmp(basename($b), basename($a));
        });
        return $files;
    }

    /** Microseconds since epoch of the traced request (0 when unknown). */
    private static function traceRecencyKey(string $file): int
    {
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return 0;
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return 0;
        }
        $us = $data['timestamp_us'] ?? null;
        if (is_numeric($us)) {
            return (int) $us;
        }
        $ts = $data['timestamp'] ?? null;
        if (is_numeric($ts)) {
            return (int) $ts * 1000000;
        }
        if (is_string($ts) && $ts !== '') {
            $parsed = strtotime($ts);
            return $parsed === false ? 0 : $parsed * 1000000;
        }
        return 0;
    }

    protected function getTracesDir(string $basePath): string
    {
        return $basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR .
            'traces';
    }

    /**
     * Re-redact a stored trace before any CLI display/export/replay use.
     * Traces written before the 2026-12-11 canary fix can contain raw
     * secrets in path segments, exception messages, SQL literals, user
     * agents, custom headers and neutral-key bodies; reading them back
     * must not re-leak what the writer now redacts.
     *
     * @param array<mixed, mixed> $data
     * @return array<string, mixed>
     */
    protected function sanitizeTrace(array $data): array
    {
        $stringKeyed = [];
        foreach ($data as $key => $value) {
            if (is_string($key)) {
                $stringKeyed[$key] = $value;
            }
        }
        return \Siro\Core\Logger::sanitizeTraceData($stringKeyed);
    }

    // ── Post-v1.6.1 CLI lane helpers ──────────────────────────────────

    /**
     * R1C-N5: reject traversal in a raw generator name BEFORE studly()
     * mangling. Mangling silently turned `../Widget` into `Widget`
     * (exit 0, file written) — the name was never validated. A generator
     * name must be a plain identifier-ish string: no path separators,
     * no `..`, no NUL bytes. Call on the RAW name, before any
     * studly()/normalize step.
     */
    protected function requireSafeGeneratorName(string $rawName, string $kind, string $example): bool
    {
        if (
            $rawName === '' || str_contains($rawName, '/') || str_contains($rawName, '\\')
            || str_contains($rawName, '..') || str_contains($rawName, "\0")
        ) {
            $this->write(
                "Invalid {$kind} name '{$rawName}': names must not contain path separators, '..', or NUL bytes."
            );
            $this->write("  Example: {$example}");
            return false;
        }
        return true;
    }

    /** R1C-N7: is this path absolute (POSIX or Windows)? */
    protected static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || str_starts_with($path, '\\')
            || (bool) preg_match('/^[A-Za-z]:[\\\\\\/]/', $path);
    }

    /** R1C-N7: lexical `.`/`..` resolution (no filesystem access). */
    protected static function normalizePath(string $path): string
    {
        $path = str_replace('\\', '/', $path);
        $isAbsolute = str_starts_with($path, '/');
        $parts = [];
        foreach (explode('/', $path) as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }
            if ($part === '..') {
                array_pop($parts);
                continue;
            }
            $parts[] = $part;
        }
        $normalized = implode('/', $parts);
        return $isAbsolute ? '/' . $normalized : $normalized;
    }

    /**
     * R1C-N7: resolve a generator `--output` path. Refuses writes outside
     * the project root and refuses overwriting an existing file, unless
     * `--force` is passed. Returns the absolute target path, or null after
     * printing an error (the caller must then return 1 without writing).
     * A directory as target always errors.
     */
    protected function resolveGeneratorOutput(string $output, string $basePath, bool $force): ?string
    {
        $root = rtrim(self::normalizePath($basePath), '/');
        $target = self::isAbsolutePath($output)
            ? self::normalizePath($output)
            : self::normalizePath($root . '/' . $output);
        if (!$force) {
            if ($target !== $root && !str_starts_with($target, $root . '/')) {
                $this->error("Refusing to write outside the project root: {$output}");
                $this->write('  Use --force to write outside the project root.');
                return null;
            }
            if (is_file($target)) {
                $this->error("File already exists: {$output}");
                $this->write('  Use --force to overwrite it.');
                return null;
            }
        }
        if (is_dir($target)) {
            $this->error("Cannot write to a directory: {$output}");
            return null;
        }
        return $target;
    }

    /**
     * L17: render an internal file path relative to the project root so
     * error output never leaks absolute server paths.
     */
    protected function relativePath(string $path, string $basePath): string
    {
        $normalized = self::normalizePath($path);
        $root = rtrim(self::normalizePath($basePath), '/');
        if ($normalized === $root) {
            return '.';
        }
        if (str_starts_with($normalized, $root . '/')) {
            return substr($normalized, strlen($root) + 1);
        }
        // Outside the project: show it relative to the framework root when
        // possible, else just the basename — never the full absolute path.
        $frameworkRoot = self::normalizePath(dirname(__DIR__));
        if (str_starts_with($normalized, $frameworkRoot . '/')) {
            return 'siro-core/' . substr($normalized, strlen($frameworkRoot) + 1);
        }
        return basename($normalized);
    }

    /**
     * R1A-note-2: detect inet_aton-style encoded IP literals — the forms
     * curl resolves differently from the host string the operator sees in
     * the trace (hex `0x7f000001`, octal `0177.0.0.1`, short forms `127.1`,
     * single numbers `2130706433`). A canonical dotted quad (four decimal
     * octets, no leading zeros, no `0x`) is NOT encoded and returns false.
     */
    protected static function isEncodedIpLiteral(string $host): bool
    {
        $host = strtolower(trim($host));
        if (preg_match('/^(.+):(\d+)$/', $host, $m) === 1) {
            $host = $m[1];
        }
        if ($host === '' || str_contains($host, '[') || str_contains($host, ':')) {
            return false; // IPv6 / bracketed — not an inet_aton literal.
        }
        $parts = explode('.', $host);
        if (count($parts) > 4) {
            return false; // not an IP literal at all (a hostname)
        }
        if (count($parts) < 4) {
            // Short form / single number: encoded only when every part
            // looks numeric or hex (else it is a hostname like "localhost").
            foreach ($parts as $part) {
                if (preg_match('/^(0x[0-9a-f]+|0[0-7]*|[0-9]+)$/', $part) !== 1) {
                    return false;
                }
            }
            return true;
        }
        // Four parts: encoded unless all four are plain decimal octets.
        foreach ($parts as $part) {
            if (preg_match('/^0x[0-9a-f]+$/', $part) === 1) {
                return true;
            }
            if (preg_match('/^0[0-9]+$/', $part) === 1) {
                return true; // leading zero → octal
            }
            if (preg_match('/^[0-9]+$/', $part) !== 1) {
                return false; // non-numeric part → hostname, not a literal
            }
            if ((int) $part > 255) {
                return false; // not a valid quad; hostname-ish
            }
        }
        return false;
    }

    /**
     * R1A-note-2: shared replay-host validation.
     *
     * TRUST BOUNDARY: replay targets are operator-controlled local dev
     * servers — localhost and private hosts are the POINT of replay and
     * are NOT blocked. This validator only rejects hosts curl would
     * interpret differently from what the operator sees (malformed
     * syntax, out-of-range ports, encoded IP literals). A plain
     * dotted-quad literal such as 169.254.169.254 is accepted: the
     * operator explicitly recorded it in their own trace. The
     * authoritative SSRF guard for server-side requests remains
     * Http::validateUrl(); replay is a local operator tool whose
     * targets come from the operator's own traces.
     */
    protected static function isSafeReplayHost(string $host): bool
    {
        $host = trim($host);
        if ($host === '') {
            return false;
        }
        // [ipv6] or [ipv6]:port
        if (str_starts_with($host, '[')) {
            if (preg_match('/^\[([0-9a-fA-F:]+)\](?::(\d+))?$/', $host, $m) !== 1) {
                return false;
            }
            if (filter_var($m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
                return false;
            }
            if (isset($m[2]) && ((int) $m[2] < 1 || (int) $m[2] > 65535)) {
                return false;
            }
            return true;
        }
        $port = null;
        if (preg_match('/^(.+):(\d+)$/', $host, $m) === 1) {
            $host = $m[1];
            $port = (int) $m[2];
        } elseif (str_contains($host, ':')) {
            return false; // bare colon without a numeric port
        }
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return false;
        }
        if (self::isEncodedIpLiteral($host)) {
            return false;
        }
        // Hostname or canonical dotted quad: letters, digits, dots, hyphens.
        if (preg_match('/^[A-Za-z0-9]([A-Za-z0-9.\-]*[A-Za-z0-9])?$/', $host) !== 1) {
            return false;
        }
        // A dotted quad must be four valid octets.
        $parts = explode('.', $host);
        if (count($parts) === 4 && preg_match('/^[0-9.]+$/', $host) === 1) {
            foreach ($parts as $part) {
                if ($part === '' || (int) $part > 255) {
                    return false;
                }
            }
        }
        return true;
    }
}
