<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

/**
 * Replay the last trace or a specific trace by ID.
 *
 * Delegates to LogReplayCommand. If no trace_id provided,
 * automatically finds and replays the most recent trace.
 * Supports --edit, --diff, --dry-run flags passed through to log:replay.
 *
 * @package Siro\Core\Commands
 */
final class ReplayCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport;

    public function __construct(private readonly string $basePath)
    {
    }

    /** @param array<int, string> $args */
    public function run(array $args): int
    {
        $traceId = '';
        $flags = [];

        foreach ($args as $arg) {
            if ($traceId === '' && !str_starts_with($arg, '--')) {
                $traceId = $arg;
            } else {
                $flags[] = $arg;
            }
        }

        if ($traceId === '') {
            $traceDir = $this->getTracesDir($this->basePath);
            $rawFiles = $this->findTraceFiles($traceDir);
            if ($rawFiles === []) {
                $this->write('No traces found. Run an API request first.');
                return 0; // F9: empty result = success, not an error.
            }
            $rawFiles = $this->sortTracesNewestFirst($rawFiles);
            $traceId = basename($rawFiles[0], '.json');
            $this->write('Replaying last trace: ' . $traceId);
        }

        // Delegate: traceId FIRST, then flags
        $consoleArgs = array_merge(['siro', 'log:replay', $traceId], $flags);
        $_SERVER['argv'] = $consoleArgs;
        $_SERVER['argc'] = count($consoleArgs);

        $console = new \Siro\Core\Console($this->basePath);
        return $console->run($consoleArgs);
    }

}
