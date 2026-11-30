<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

/**
 * Request statistics.
 *
 * F8 (post-v1.6.1): reads the structured request TRACE files
 * (storage/logs/traces), the same source `log:top`, `log:export`,
 * `trace:list`, `debug:last` and `replay` use. The old implementation
 * read only the lossy daily text logs (storage/logs/daily), so a request
 * recorded by `api:test` (which writes traces, never daily lines) was
 * invisible here — the commands disagreed about the same traffic.
 * Daily logs are still written for humans, but they are not the stats
 * source of truth.
 */
final class LogStatsCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport;

    public function __construct(private readonly string $basePath)
    {
    }

    /** @param array<int, string> $args */
    public function run(array $args): int
    {
        $days = 1;

        foreach ($args as $arg) {
            if (str_starts_with($arg, '--days=')) {
                $days = max(1, (int) substr($arg, 7));
            }
        }

        $cutoff = time() - ($days * 86400);
        $tracesDir = $this->getTracesDir($this->basePath);
        $files = $this->findRecentTraceFiles($tracesDir, 10000);
        $files = array_values(array_filter(
            $files,
            static fn(string $f): bool => ($mtime = filemtime($f)) !== false && $mtime >= $cutoff
        ));

        $this->write("  \033[1;33mRequest Statistics (last {$days} day(s))\033[0m");
        $this->write('');

        $totalRequests = 0;
        $statusCounts = [];
        $methodCounts = [];
        $totalTime = 0.0;
        $slowCount = 0;

        foreach ($files as $file) {
            $data = json_decode((string) file_get_contents($file), true);
            if (!is_array($data)) {
                continue;
            }
            $totalRequests++;
            $status = $data['status'] ?? 0;
            if (is_numeric($status)) {
                $s = (int) $status;
                $statusCounts[$s] = ($statusCounts[$s] ?? 0) + 1;
            }
            $methodRaw = $data['method'] ?? '';
            $method = is_string($methodRaw) ? strtoupper($methodRaw) : '';
            if ($method !== '') {
                $methodCounts[$method] = ($methodCounts[$method] ?? 0) + 1;
            }
            $ms = $data['time_ms'] ?? 0;
            if (is_numeric($ms)) {
                $ms = (float) $ms;
                $totalTime += $ms;
                if ($ms > 100) {
                    $slowCount++;
                }
            }
        }

        if ($totalRequests === 0) {
            $this->write('  No request logs found for this period.');
            return 0;
        }

        $this->write("  \033[1mSummary\033[0m");
        $this->write("    Total Requests:  {$totalRequests}");
        $this->write("    Avg Response:    " . number_format($totalTime / $totalRequests, 2) . "ms");
        $this->write("    Slow (>100ms):   {$slowCount}");
        $this->write('');

        // Status code bar chart
        $this->write("  \033[1mBy Status Code\033[0m");
        ksort($statusCounts);
        foreach ($statusCounts as $code => $count) {
            $color = $code >= 500 ? '31' : ($code >= 400 ? '33' : '32');
            $bar = str_repeat('█', max(1, (int) ($count / max(1, $totalRequests) * 30)));
            $pct = round($count / $totalRequests * 100, 1);
            $this->write("    \033[{$color}m{$code}\033[0m {$bar} {$count} ({$pct}%)");
        }
        $this->write('');

        // Method bar chart
        $this->write("  \033[1mBy Method\033[0m");
        foreach ($methodCounts as $method => $count) {
            $bar = str_repeat('█', max(1, (int) ($count / max(1, $totalRequests) * 30)));
            $pct = round($count / $totalRequests * 100, 1);
            $this->write("    \033[36m{$method}\033[0m    {$bar} {$count} ({$pct}%)");
        }

        $this->write('');
        $this->write('  Run "php siro log:tail" for real-time log view.');
        return 0;
    }
}
