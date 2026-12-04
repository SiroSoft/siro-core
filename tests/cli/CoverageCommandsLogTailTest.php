<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Cli;

use PHPUnit\Framework\TestCase;
use Siro\Core\Commands\LogTailCommand;

/**
 * Coverage lane A: LogTailCommand (trace tailing + --follow).
 */
final class CoverageCommandsLogTailTest extends TestCase
{
    private string $tempDir = '';
    private string $tracesDir = '';

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/siro_cov_a_log_' . bin2hex(random_bytes(4));
        $this->tracesDir = $this->tempDir . '/storage/logs/traces';
        mkdir($this->tracesDir, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->tempDir);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (
            new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            ) as $entry
        ) {
            /** @var \SplFileInfo $entry */
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($dir);
    }

    /** @param array<string, mixed> $data */
    private function writeTrace(string $name, array $data, ?int $mtime = null): void
    {
        $path = $this->tracesDir . '/' . $name;
        file_put_contents($path, json_encode($data));
        if ($mtime !== null) {
            touch($path, $mtime);
        }
    }

    /** @return array{0: int, 1: string} */
    private function runCmd(array $args): array
    {
        ob_start();
        try {
            $code = (new LogTailCommand($this->tempDir))->run($args);
        } finally {
            $out = (string) ob_get_clean();
        }
        return [$code, $out];
    }

    private function trace(string $path, int $status = 200, float $ms = 12.0, string $method = 'GET'): array
    {
        return [
            'started_at' => '2026-12-04 10:00:00',
            'method' => $method,
            'path' => $path,
            'status' => $status,
            'time_ms' => $ms,
        ];
    }

    public function testNoTracesFound(): void
    {
        rmdir($this->tracesDir);
        [$code, $out] = $this->runCmd([]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('No traces found in ', $out);
    }

    public function testTailAllRequests(): void
    {
        $this->writeTrace('a.json', $this->trace('/api/users', 200, 12.0));
        $this->writeTrace('b.json', $this->trace('/api/missing', 404, 8.0));
        $this->writeTrace('c.json', $this->trace('/api/boom', 500, 300.0, 'POST'));
        [$code, $out] = $this->runCmd([]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Tail: traces', $out);
        $this->assertStringContainsString('Type: request | Lines: 20', $out);
        $this->assertStringContainsString('GET /api/users 200 12ms', $out);
        $this->assertStringContainsString('GET /api/missing 404 8ms', $out);
        $this->assertStringContainsString('POST /api/boom 500 300ms', $out);
    }

    public function testTailSlowFilter(): void
    {
        $this->writeTrace('a.json', $this->trace('/api/fast', 200, 50.0));
        $this->writeTrace('b.json', $this->trace('/api/slow', 200, 250.0));
        [$code, $out] = $this->runCmd(['--type=slow']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('/api/slow 200 250ms', $out);
        $this->assertStringNotContainsString('/api/fast', $out);
    }

    public function testTailErrorFilter(): void
    {
        $this->writeTrace('a.json', $this->trace('/api/ok', 200, 10.0));
        $this->writeTrace('b.json', $this->trace('/api/err', 500, 40.0));
        $err = $this->trace('/api/exc', 200, 20.0);
        $err['exception'] = 'RuntimeException: cov';
        $this->writeTrace('c.json', $err);
        [$code, $out] = $this->runCmd(['--type=error']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('/api/err 500', $out);
        $this->assertStringContainsString('/api/exc 200', $out);
        $this->assertStringNotContainsString('/api/ok', $out);
    }

    public function testTailUnknownTypeMatchesNothing(): void
    {
        $this->writeTrace('a.json', $this->trace('/api/users'));
        [$code, $out] = $this->runCmd(['--type=bogus']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString("No 'bogus' traces found.", $out);
    }

    public function testTailLinesLimitTakesNewest(): void
    {
        $now = time();
        for ($i = 1; $i <= 8; $i++) {
            $this->writeTrace("t{$i}.json", $this->trace('/api/item' . $i), $now - (8 - $i));
        }
        [$code, $out] = $this->runCmd(['--lines=5']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Lines: 5', $out);
        foreach ([4, 5, 6, 7, 8] as $i) {
            $this->assertStringContainsString('/api/item' . $i, $out);
        }
        foreach ([1, 2, 3] as $i) {
            $this->assertStringNotContainsString('/api/item' . $i, $out);
        }
    }

    public function testTailLinesClampedToMinimumFive(): void
    {
        $this->writeTrace('a.json', $this->trace('/api/users'));
        [$code, $out] = $this->runCmd(['--lines=2']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Lines: 5', $out);
    }

    public function testTailSkipsMalformedAndNonObjectTraces(): void
    {
        file_put_contents($this->tracesDir . '/bad.json', '{not json');
        $this->writeTrace('list.json', ['x' => 1] + $this->trace('/api/kept'));
        // A JSON list has only numeric keys: they are dropped, the entry
        // still prints with defaults.
        file_put_contents($this->tracesDir . '/arr.json', '[1, 2, 3]');
        [$code, $out] = $this->runCmd([]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('/api/kept', $out);
        $this->assertStringContainsString('? / 0 0ms', $out);
    }

    public function testTailStatusColors(): void
    {
        $this->writeTrace('a.json', $this->trace('/api/err', 500, 10.0));
        $this->writeTrace('b.json', $this->trace('/api/nf', 404, 10.0));
        $this->writeTrace('c.json', $this->trace('/api/redir', 301, 10.0));
        $this->writeTrace('d.json', $this->trace('/api/ok', 200, 10.0));
        [$code, $out] = $this->runCmd([]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString("\033[31m", $out); // 500 red
        $this->assertStringContainsString("\033[33m", $out); // 404 yellow
        $this->assertStringContainsString("\033[36m", $out); // 301 cyan
        $this->assertStringContainsString("\033[32m", $out); // 200 green
    }

    public function testTailFollowPrintsNewTracesUntilKilled(): void
    {
        // Backdate the seed trace: --follow only prints files with an
        // mtime NEWER than the newest file seen at startup, and mtime
        // granularity is one second — a fresh file written in the same
        // second would be missed.
        $this->writeTrace('a.json', $this->trace('/api/first'), time() - 5);
        $worktree = dirname(__DIR__, 2);
        $runner = $this->tempDir . '/logtail-runner.php';
        file_put_contents($runner, <<<PHP
<?php
declare(strict_types=1);
require '{$worktree}/vendor/autoload.php';
exit((new \Siro\Core\Commands\LogTailCommand(\$argv[1]))->run(['--follow']));
PHP);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(['setsid', 'php8.4', $runner, $this->tempDir], $descriptors, $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $status = proc_get_status($proc);
        $pgid = (int) $status['pid'];
        $out = '';
        try {
            // Wait for the "Watching" banner, then drop a fresh trace.
            $deadline = microtime(true) + 8.0;
            while (microtime(true) < $deadline && !str_contains($out, 'Watching for new entries')) {
                $chunk = stream_get_contents($pipes[1]);
                if (is_string($chunk)) {
                    $out .= $chunk;
                }
                usleep(100000);
            }
            $this->assertStringContainsString('Watching for new entries', $out);
            $this->assertStringContainsString('/api/first', $out);
            $this->writeTrace('fresh.json', $this->trace('/api/fresh', 201, 5.0));
            $deadline = microtime(true) + 8.0;
            while (microtime(true) < $deadline && !str_contains($out, '/api/fresh')) {
                $chunk = stream_get_contents($pipes[1]);
                if (is_string($chunk)) {
                    $out .= $chunk;
                }
                usleep(100000);
            }
            $this->assertStringContainsString('/api/fresh 201', $out);
        } finally {
            if ($pgid > 0) {
                posix_kill(-$pgid, SIGTERM);
            }
            $deadline = microtime(true) + 5.0;
            do {
                $st = proc_get_status($proc);
                if (!$st['running']) {
                    break;
                }
                usleep(100000);
            } while (microtime(true) < $deadline);
            if (proc_get_status($proc)['running']) {
                posix_kill(-$pgid, SIGKILL);
            }
            $rest = stream_get_contents($pipes[1]);
            if (is_string($rest)) {
                $out .= $rest;
            }
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }
        $this->assertStringContainsString('/api/fresh 201', $out);
    }

    public function testTailFollowInProcess(): void
    {
        // Backdated seed trace (see the subprocess variant): the fresh
        // file must have a strictly newer mtime to be picked up.
        $this->writeTrace('a.json', $this->trace('/api/first'), time() - 5);
        $pid = pcntl_fork();
        $this->assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            // Child: drop a fresh trace after the parent starts following.
            sleep(1);
            file_put_contents(
                $this->tracesDir . '/fresh.json',
                (string) json_encode($this->trace('/api/fresh', 201, 5.0))
            );
            exit(0);
        }
        // Parent: SIGALRM stops the endless follow loop by throwing out
        // of it (the subprocess variant proves the same behaviour across
        // processes; this one exists so pcov sees the loop body).
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function (): void {
            throw new \RuntimeException('cov-stop-follow');
        });
        pcntl_alarm(4);
        $out = '';
        try {
            ob_start();
            try {
                (new LogTailCommand($this->tempDir))->run(['-f']);
            } finally {
                $out = (string) ob_get_clean();
            }
        } catch (\RuntimeException $e) {
            $this->assertSame('cov-stop-follow', $e->getMessage());
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals(false);
            $deadline = microtime(true) + 3.0;
            $status = 0;
            while (pcntl_waitpid($pid, $status, WNOHANG) === 0 && microtime(true) < $deadline) {
                usleep(100000);
            }
            if (pcntl_waitpid($pid, $status, WNOHANG) === 0) {
                posix_kill($pid, SIGKILL);
                pcntl_waitpid($pid, $status);
            }
        }
        $this->assertStringContainsString('Watching for new entries', $out);
        $this->assertStringContainsString('/api/first', $out);
        $this->assertStringContainsString('/api/fresh 201', $out);
    }
}
