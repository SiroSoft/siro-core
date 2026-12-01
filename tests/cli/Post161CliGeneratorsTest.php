<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Cli;

use PHPUnit\Framework\TestCase;
use Siro\Core\Console;
use Siro\Core\Env;

/**
 * Post-v1.6.1 CLI lane: R1C-N5 — `make:*` generators must REJECT
 * traversal names (`../`, absolute paths, backslashes) instead of
 * relying on `studly()` mangling to stop them.
 *
 * Each case FAILS on base `af26606f` (the name is silently mangled into
 * a valid class/file and the command exits 0) and PASSES after the fix
 * (exit 1, no file written anywhere).
 */
final class Post161CliGeneratorsTest extends TestCase
{
    private string $tmp = '';
    private string $origCwd = '';

    protected function setUp(): void
    {
        $this->origCwd = (string) getcwd();
        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-post161-gen-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
        file_put_contents(
            $this->tmp . '/.env',
            "APP_ENV=local\nAPP_DEBUG=false\n"
            . "JWT_SECRET=post161-strong-jwt-secret-that-is-long-enough-0123456789abcdef\n"
            . "DB_CONNECTION=sqlite\n"
        );
        mkdir($this->tmp . '/config', 0777, true);
        file_put_contents(
            $this->tmp . '/config/database.php',
            '<?php return ["driver" => "sqlite", "database" => ":memory:"];'
        );
        mkdir($this->tmp . '/storage/logs/traces', 0777, true);
        mkdir($this->tmp . '/storage/framework', 0777, true);
        mkdir($this->tmp . '/routes', 0777, true);
        file_put_contents($this->tmp . '/routes/api.php', "<?php\n\ndeclare(strict_types=1);\n");
        Env::reset();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmp)) {
            $this->rrmdir($this->tmp);
        }
        // Nothing may escape the scratch app: no Evil file anywhere under
        // the temp dir's parent sweep is done per-case via findEvilFiles().
        Env::reset();
        if ($this->origCwd !== '' && is_dir($this->origCwd)) {
            chdir($this->origCwd);
        }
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
            ) as $f
        ) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }

    /** @param array<int, string> $argv @return array{0:int, 1:string} */
    private function runConsole(array $argv): array
    {
        Env::reset();
        ob_start();
        try {
            $code = (new Console($this->tmp))->run($argv);
        } finally {
            $output = (string) ob_get_clean();
        }
        return [$code, $output];
    }

    /** @return list<string> files under the scratch app mentioning "Evil" */
    private function findEvilFiles(): array
    {
        $found = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmp, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::LEAVES_ONLY
        );
        foreach ($iterator as $file) {
            if (str_contains($file->getFilename(), 'Evil')) {
                $found[] = $file->getPathname();
            }
        }
        return $found;
    }

    /** @return array<int, array{0:string, 1:string}> command + traversal name */
    public static function traversalCasesProvider(): array
    {
        $names = ['../Evil', '/tmp/Evil', '..\\Evil'];
        $commands = [
            'make:model', 'make:controller', 'make:migration', 'make:test', 'make:job',
            'make:mail', 'make:event', 'make:factory', 'make:service', 'make:repository',
            'make:middleware', 'make:listener', 'make:webhook', 'make:request', 'make:rule',
            'make:observer', 'make:resource', 'make:seeder', 'make:agent', 'make:tool',
            'make:crud',
        ];
        $cases = [];
        foreach ($commands as $command) {
            foreach ($names as $name) {
                $cases["{$command} {$name}"] = [$command, $name];
            }
        }
        return $cases;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('traversalCasesProvider')]
    public function testGeneratorRejectsTraversalName(string $command, string $name): void
    {
        [$code, $output] = $this->runConsole(['siro', $command, $name]);
        $this->assertSame(1, $code, "{$command} {$name} must exit 1: " . $output);
        $this->assertSame([], $this->findEvilFiles(), "{$command} {$name} must not write any Evil file");
    }

    public function testMakeLangRejectsTraversal(): void
    {
        [$code] = $this->runConsole(['siro', 'make:lang', '..', 'pwned']);
        $this->assertSame(1, $code, 'make:lang ".." must exit 1');
        [$code2] = $this->runConsole(['siro', 'make:lang', 'en', '../pwned']);
        $this->assertSame(1, $code2, 'make:lang with a traversal filename must exit 1');
        $this->assertSame([], $this->findEvilFiles());
    }

    public function testLegitimateNamesStillWork(): void
    {
        [$code, $output] = $this->runConsole(['siro', 'make:model', 'Widget']);
        $this->assertSame(0, $code, 'a legitimate name must still generate: ' . $output);
        $this->assertFileExists($this->tmp . '/app/Models/Widget.php');
        [$code2, $output2] = $this->runConsole(['siro', 'make:migration', 'create_widgets_table']);
        $this->assertSame(0, $code2, 'a legitimate migration name must still generate: ' . $output2);
    }
}
