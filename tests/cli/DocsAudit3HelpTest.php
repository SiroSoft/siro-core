<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Cli;

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Siro\Core\Config;
use Siro\Core\Console;
use Siro\Core\Env;

/**
 * Regression tests for audit #3 docs findings R2-N3, R2-N4, R2-N8 (docs lane):
 *
 * N3 — `help make:crud` / `list` omitted the `--with-rbac`,
 * `--without-service`, and `--without-repository` flags the command
 * accepts (and `docs/CLI.md` documents). The registry usage string is
 * what both surfaces print, so it must carry the full flag set.
 * N4 — the three Ai commands (`ai:test-connection`, `make:agent`,
 * `make:tool`) printed no EXPERIMENTAL marker in live help, although
 * the Ai track is EXPERIMENTAL.
 * N8 — `help make:auth` never mentioned the 4 migrations it generates.
 *
 * Each test fails on base 6c9cb12 (help/list text lacks the strings)
 * and passes after the fix.
 */
final class DocsAudit3HelpTest extends TestCase
{
    private Console $console;
    private string $tempDir;

    protected function setUp(): void
    {
        Env::reset();
        Config::reset();

        $this->tempDir = sys_get_temp_dir() . '/siro_docs_audit3_' . bin2hex(random_bytes(4));
        @mkdir($this->tempDir . '/storage/framework', 0777, true);

        $this->console = new Console($this->tempDir);
    }

    protected function tearDown(): void
    {
        $this->rrmdir($this->tempDir);
        Env::reset();
        Config::reset();
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir), ['.', '..']) as $item) {
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }

    /** @param array<int, string> $argv @return array{int, string} */
    private function runConsole(array $argv): array
    {
        ob_start();
        $exit = $this->console->run($argv);
        $output = (string) ob_get_clean();
        return [$exit, $output];
    }

    #[Test]
    public function helpMakeCrudListsAllSevenFlags(): void
    {
        [$exit, $output] = $this->runConsole(['siro', 'help', 'make:crud']);
        $this->assertSame(0, $exit);
        $flags = ['--simple', '--seed', '--force', '--with-rbac', '--public', '--without-service', '--without-repository'];
        foreach ($flags as $flag) {
            $this->assertStringContainsString($flag, $output, "help make:crud must list $flag");
        }
    }

    #[Test]
    public function listShowsFullMakeCrudUsage(): void
    {
        [$exit, $output] = $this->runConsole(['siro', 'list']);
        $this->assertSame(0, $exit);
        foreach (['--with-rbac', '--without-service', '--without-repository'] as $flag) {
            $this->assertStringContainsString($flag, $output, "list must show make:crud $flag");
        }
    }

    #[Test]
    public function aiCommandsAreMarkedExperimentalInHelp(): void
    {
        foreach (['ai:test-connection', 'make:agent', 'make:tool'] as $command) {
            [$exit, $output] = $this->runConsole(['siro', 'help', $command]);
            $this->assertSame(0, $exit, "help $command should exit 0");
            $this->assertStringContainsString(
                'EXPERIMENTAL',
                $output,
                "help $command must carry the EXPERIMENTAL marker"
            );
        }
    }

    #[Test]
    public function helpMakeAuthMentionsMigrations(): void
    {
        [$exit, $output] = $this->runConsole(['siro', 'help', 'make:auth']);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('migration', strtolower($output), 'help make:auth must mention migrations');
    }
}
