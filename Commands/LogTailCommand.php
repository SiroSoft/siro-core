<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

/**
 * Tail recent requests.
 *
 * F8 (post-v1.6.1): reads the structured request TRACE files
 * (storage/logs/traces), the same source `log:top`, `log:export`,
 * `trace:list`, `debug:last` and `replay` use. The old implementation
 * read only the daily text logs (storage/logs/daily), so a request
 * recorded by `api:test` (which writes traces, never daily lines) was
 * invisible here — `log:tail` and `log:top` disagreed about the same
 * traffic.
 *
 * `--type` filters the traces: `request` (all), `slow` (time_ms > 100),
 * `error` (status >= 500 or an exception recorded); any other type
 * matches nothing and exits 0 (F9: empty result = success).
 */
final class LogTailCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport;

    public function __construct(private readonly string $basePath)
    {
    }

    /** @param array<int, string> $args */
    public function run(array $args): int
    {
        $type = 'request'; // default
        $lines = 20;
        $follow = false;

        foreach ($args as $arg) {
            if (str_starts_with($arg, '--type=')) {
                $type = substr($arg, 7);
            } elseif (str_starts_with($arg, '--lines=')) {
                $lines = max(5, (int) substr($arg, 8));
            } elseif ($arg === '--follow' || $arg === '-f') {
                $follow = true;
            }
        }

        $tracesDir = $this->getTracesDir($this->basePath);
        $files = $this->findRecentTraceFiles($tracesDir, 10000);
        if ($files === []) {
            // F9: empty result = success, not an error.
            $this->write("No traces found in {$tracesDir}");
            return 0;
        }
        // Oldest first so the tail reads chronologically.
        usort($files, static fn(string $a, string $b): int => filemtime($a) <=> filemtime($b));

        $entries = [];
        foreach ($files as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            if (!is_array($data)) {
                continue;
            }
            // Trace files are string-keyed objects; drop any non-string
            // keys so downstream code can rely on array<string, mixed>.
            /** @var array<string, mixed> $data */
            $data = array_filter(
                $data,
                static fn(int|string $key): bool => is_string($key),
                ARRAY_FILTER_USE_KEY
            );
            if ($this->matchesType($data, $type)) {
                $entries[] = $data;
            }
        }

        if ($entries === []) {
            $this->write("No '{$type}' traces found.");
            return 0;
        }

        $this->write("  \033[1;33mTail: traces\033[0m");
        $this->write("  \033[90mType: {$type} | Lines: {$lines}\033[0m");
        $this->write('');

        $slice = array_slice($entries, -$lines);
        foreach ($slice as $data) {
            $this->printTraceLine($data);
        }

        if ($follow) {
            $this->write('');
            $this->write("  \033[33mWatching for new entries... (Ctrl+C to stop)\033[0m");
            // Honor SIGTERM/SIGINT: Console::run() registers handlers, but
            // they only run if signals are dispatched. Enable async signals
            // when pcntl is available (guarded so non-pcntl builds keep
            // working) and dispatch on every loop iteration, so `timeout`
            // / Ctrl+C actually stops the follow loop instead of hanging
            // until SIGKILL.
            if (function_exists('pcntl_async_signals')) {
                pcntl_async_signals(true);
            }
            // Track every file the initial scan saw (path => mtime, size,
            // whether it was already printed). A fresh trace is any file
            // NOT in this set — its mtime is irrelevant. The old code
            // compared mtimes against the newest file seen at startup,
            // and mtime granularity is 1s, so a trace created in the
            // same second as the newest startup file was silently
            // missed. Widening the check to `>=` is not a fix: it would
            // re-print the newest startup file on every poll.
            /** @var array<string, array{mtime: int, size: int, printed: bool}> $seen */
            $seen = [];
            foreach ($files as $file) {
                $mtime = filemtime($file);
                $size = filesize($file);
                $seen[$file] = [
                    'mtime' => $mtime === false ? 0 : $mtime,
                    'size' => $size === false ? 0 : $size,
                    'printed' => true,
                ];
            }
            // @phpstan-ignore-next-line while.alwaysTrue
            while (true) {
                if (function_exists('pcntl_signal_dispatch')) {
                    pcntl_signal_dispatch();
                }
                $newFiles = $this->findRecentTraceFiles($tracesDir, 10000);
                // Drop entries for files deleted since the last poll, so
                // a later file reusing the same path is treated as new.
                $seen = array_intersect_key($seen, array_flip($newFiles));
                $fresh = [];
                foreach ($newFiles as $file) {
                    $mtime = filemtime($file);
                    $size = filesize($file);
                    $mtime = $mtime === false ? 0 : $mtime;
                    $size = $size === false ? 0 : $size;
                    $prev = $seen[$file] ?? null;
                    if ($prev === null) {
                        $fresh[$file] = $mtime;
                        $seen[$file] = ['mtime' => $mtime, 'size' => $size, 'printed' => false];
                    } elseif ($prev['mtime'] !== $mtime || $prev['size'] !== $size) {
                        if ($prev['printed']) {
                            // Already printed; the file changed underneath
                            // us (e.g. rewritten). Record the new state
                            // but never print it twice.
                            $seen[$file] = ['mtime' => $mtime, 'size' => $size, 'printed' => true];
                        } else {
                            // Seen but never printed (malformed or
                            // filtered out on the first read) and changed
                            // since — give it another chance.
                            $fresh[$file] = $mtime;
                            $seen[$file] = ['mtime' => $mtime, 'size' => $size, 'printed' => false];
                        }
                    }
                }
                if ($fresh !== []) {
                    asort($fresh);
                    foreach (array_keys($fresh) as $file) {
                        $printedNow = false;
                        $data = json_decode((string) file_get_contents($file), true);
                        if (is_array($data)) {
                            /** @var array<string, mixed> $data */
                            $data = array_filter(
                                $data,
                                static fn(int|string $key): bool => is_string($key),
                                ARRAY_FILTER_USE_KEY
                            );
                            if ($this->matchesType($data, $type)) {
                                $this->printTraceLine($data);
                                $printedNow = true;
                            }
                        }
                        $mtime = filemtime($file);
                        $size = filesize($file);
                        $seen[$file] = [
                            'mtime' => $mtime === false ? 0 : $mtime,
                            'size' => $size === false ? 0 : $size,
                            'printed' => ($seen[$file]['printed'] ?? false) || $printedNow,
                        ];
                    }
                }
                usleep(250000);
            }
        }

        return 0;
    }

    /** @param array<string, mixed> $data */
    private function matchesType(array $data, string $type): bool
    {
        return match ($type) {
            'request' => true,
            'slow' => is_numeric($data['time_ms'] ?? null) && (float) $data['time_ms'] > 100,
            'error' => (is_numeric($data['status'] ?? null) && (int) $data['status'] >= 500)
                || isset($data['exception']) || isset($data['error']),
            default => false,
        };
    }

    /** @param array<string, mixed> $data */
    private function printTraceLine(array $data): void
    {
        $ts = $this->safeStr($data['started_at'] ?? $data['timestamp'] ?? '');
        $method = strtoupper($this->safeStr($data['method'] ?? '?'));
        $path = $this->safeStr($data['path'] ?? '/');
        $status = is_numeric($data['status'] ?? null) ? (int) $data['status'] : 0;
        $ms = $data['time_ms'] ?? 0;
        $msStr = is_numeric($ms) ? number_format((float) $ms, 0) . 'ms' : $this->safeStr($ms);
        $line = "[{$ts}] {$method} {$path} {$status} {$msStr}";
        $this->printLine($line);
    }

    private function printLine(string $line): void
    {
        $line = rtrim($line);
        if ($line === '') {
            return;
        }

        // Color by status code
        if (preg_match('/\b(\d{3})\b/', $line, $m)) {
            $status = (int) $m[1];
            if ($status >= 500) {
                $line = "\033[31m{$line}\033[0m";
            } elseif ($status >= 400) {
                $line = "\033[33m{$line}\033[0m";
            } elseif ($status >= 300) {
                $line = "\033[36m{$line}\033[0m";
            } elseif ($status >= 200) {
                $line = "\033[32m{$line}\033[0m";
            }
        }

        // NOTE: no keyword coloring here — a word-boundary regex would
        // also match inside paths (e.g. "/api/slow") and corrupt them
        // with escape codes. Status-code coloring above is the signal.

        $this->write('  ' . $line);
    }
}
