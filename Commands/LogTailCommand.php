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
            $lastSeen = 0;
            foreach ($files as $file) {
                $mtime = filemtime($file);
                if ($mtime !== false && $mtime > $lastSeen) {
                    $lastSeen = $mtime;
                }
            }
            // @phpstan-ignore-next-line while.alwaysTrue
            while (true) {
                if (function_exists('pcntl_signal_dispatch')) {
                    pcntl_signal_dispatch();
                }
                $newFiles = $this->findRecentTraceFiles($tracesDir, 10000);
                $fresh = [];
                foreach ($newFiles as $file) {
                    $mtime = filemtime($file);
                    if ($mtime !== false && $mtime > $lastSeen) {
                        $fresh[$file] = $mtime;
                    }
                }
                if ($fresh !== []) {
                    asort($fresh);
                    foreach (array_keys($fresh) as $file) {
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
                            }
                        }
                        $mtime = filemtime($file);
                        if ($mtime !== false && $mtime > $lastSeen) {
                            $lastSeen = $mtime;
                        }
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
