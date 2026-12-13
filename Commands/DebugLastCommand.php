<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

/**
 * Show details of the last request trace.
 *
 * Signature command of Siro:
 *   php siro why
 *
 * Displays route, status, timing, trace ID,
 * SQL queries with slow warnings, middleware timeline,
 * exception with possible cause + suggested fix,
 * and replay shortcuts.
 *
 * @package Siro\Core\Commands
 */
final class DebugLastCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport;
    use WhyTraceDisplay;

    public function __construct(private readonly string $basePath)
    {
    }

    private const RESET = "\033[0m";
    private const RED = "\033[31m";
    private const YELLOW = "\033[33m";

    /** @param array<int, string> $args */
    public function run(array $args): int
    {
        $tracesDir = $this->getTracesDir($this->basePath);
        $rawFiles = $this->findTraceFiles($tracesDir);
        if ($rawFiles === []) {
            $this
                ->write('  ' . self::YELLOW . 'No traces found. Enable APP_DEBUG=true to capture traces.' .
                self::RESET);
            return 0; // F9: empty result = success, not an error.
        }

        $files = $this->sortTracesNewestFirst($rawFiles);
        $latest = $files[0];
        $data = json_decode((string) file_get_contents($latest), true);
        if (!is_array($data)) {
            $this->write('  ' . self::RED . 'Invalid trace file.' . self::RESET);
            return 1;
        }
        /** @var array<string, mixed> $data */
        $data = $this->sanitizeTrace($data);
        /** @var array<string, mixed> $data */
        $traceId = basename($latest, '.json');
        $method = $this->safeStr($data['method'] ?? 'GET');
        $path = $this->safeStr($data['path'] ?? '/');
        $this->displayWhyTrace($method, $path, $data, $traceId);
        return 0;
    }
}
