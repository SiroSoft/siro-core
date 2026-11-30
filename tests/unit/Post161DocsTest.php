<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Docs-consistency tests for the post-v1.6.1 backlog fix round (docs lane).
 *
 * Every assertion pins a claim that was false on base af26606f and is
 * corrected by this lane. The file as a whole FAILs on base and PASSes
 * after the fix. All checks are offline file reads — no boot, no network.
 */
final class Post161DocsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    private function read(string $rel): string
    {
        $contents = file_get_contents($this->root . DIRECTORY_SEPARATOR . $rel);
        $this->assertNotFalse($contents, "expected readable file: {$rel}");
        /** @var string $contents */
        return $contents;
    }

    public function testReadmeCommandCountMatchesRegistry(): void
    {
        // 106 *Command.php files minus MigrationBaseCommand (a trait, not a command).
        $files = glob($this->root . '/Commands/*Command.php');
        $this->assertNotFalse($files);
        $commands = array_filter($files, static fn (string $f): bool => basename($f) !== 'MigrationBaseCommand.php');
        $this->assertCount(105, $commands, 'command files on disk (excluding the trait)');

        $readme = $this->read('README.md');
        $this->assertStringContainsString('105 commands', $readme);
        $this->assertStringNotContainsString('99 commands', $readme);
    }

    public function testReadmePhpVersionMatchesComposer(): void
    {
        $composer = json_decode($this->read('composer.json'), true);
        $this->assertIsArray($composer);
        $this->assertSame('>=8.4.1', $composer['require']['php']);

        $readme = $this->read('README.md');
        $this->assertStringNotContainsString('PHP 8.2+', $readme);
        $this->assertStringContainsString('PHP 8.4', $readme);
        $this->assertStringContainsString('PHP 8.4.1+', $readme);
    }

    public function testReadmeTestCountsAndNoPsalmClaim(): void
    {
        $readme = $this->read('README.md');
        $this->assertStringContainsString('23,279 tests / 45,260 assertions', $readme);
        $this->assertStringNotContainsString('20,900+', $readme);
        $this->assertStringNotContainsString('tests-20K', $readme);
        // Psalm is not run by the gate; only PHPStan level max is claimed.
        $this->assertStringNotContainsString('Psalm', $readme);
        $this->assertStringContainsString('PHPStan (Level Max)', $readme);
    }

    public function testReadmePerfBlockStatesColdStartHonestly(): void
    {
        $readme = $this->read('README.md');
        $this->assertStringNotContainsString('Cold boot (Linux + OPcache, estimated)', $readme);
        $this->assertStringContainsString('cold start', $readme);
        $this->assertStringContainsString('85–120 ms', $readme);
    }

    public function testAppDocblockStatesColdStartHonestly(): void
    {
        $app = $this->read('App.php');
        $this->assertStringNotContainsString('~0.5ms (Linux + OPcache), ~2.4ms (Windows, cold)', $app);
        $this->assertStringContainsString('85-120 ms', $app);
        $this->assertStringContainsString('in-process re-boot', $app);
    }

    public function testNoStaleBootNumberAnywhere(): void
    {
        foreach (['CHANGELOG.md', 'UPGRADE.md', 'KNOWN_ISSUES.md', 'COVERAGE.md'] as $file) {
            $contents = $this->read($file);
            $this->assertStringNotContainsString('0.43–0.44 ms', $contents, $file);
            $this->assertStringNotContainsString('0,43–0,44 ms', $contents, $file);
        }
    }

    public function testOnboardingExists(): void
    {
        $path = $this->root . DIRECTORY_SEPARATOR . 'ONBOARDING.md';
        $this->assertFileExists($path, 'Console.php prints "Learn more: cat ONBOARDING.md"');
        $contents = $this->read('ONBOARDING.md');
        $this->assertStringContainsString('first route', strtolower($contents));
        $this->assertStringContainsString('first test', strtolower($contents));
        $this->assertStringContainsString('PHP 8.4.1+', $contents);
        $this->assertStringContainsString('sirosoft/api', $contents);
    }

    public function testModelApiDocExistsAndDatabaseLinksIt(): void
    {
        $path = $this->root . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'api'
            . DIRECTORY_SEPARATOR . 'Model.md';
        $this->assertFileExists(
            $path,
            'docs/DATABASE.md links to docs/api/Model.md'
        );
        $model = $this->read('docs/api/Model.md');
        $this->assertStringContainsString('has(', $model);
        $this->assertStringContainsString('casts', strtolower($model));
        $this->assertStringContainsString('toArray', $model);
        $this->assertStringContainsString('docs/api/Model.md', $this->read('docs/DATABASE.md'));
    }

    public function testSecuritySupportedVersionsInclude16x(): void
    {
        $security = $this->read('SECURITY.md');
        $this->assertStringContainsString('1.6.x', $security);
        $this->assertStringContainsString('1.5.x', $security);
    }

    public function testChangelogStructuredOutputWording(): void
    {
        $changelog = $this->read('CHANGELOG.md');
        $this->assertStringNotContainsString('validated with `Validator.php`', $changelog);
        $this->assertStringContainsString('StructuredOutput::validate()', $changelog);
        $this->assertStringContainsString('embeddings use the chat model by default', $changelog);
    }

    public function testApiSurfaceCounts(): void
    {
        $surface = $this->read('API_SURFACE.md');
        $this->assertStringContainsString('Version:** 1.6.1', $surface);
        $this->assertStringContainsString('All 105 Commands', $surface);
        $this->assertStringNotContainsString('All 97 Commands', $surface);
        $this->assertStringContainsString('Aliases (3)', $surface);
        $this->assertStringNotContainsString('Aliases (7)', $surface);
        foreach (['api:contract', 'make:webhook', 'route:cache', 'schedule:list', 'webhook:test'] as $command) {
            $this->assertStringContainsString("`{$command}`", $surface, "missing command row: {$command}");
        }
    }

    public function testAliasRegistryHasExactlyThree(): void
    {
        $console = $this->read('Console.php');
        $this->assertMatchesRegularExpression(
            "/private function aliases\(\): array\s*\{\s*return \[\s*'slow'\s*=>\s*'log:slow',\s*"
            . "'why'\s*=>\s*'debug:last',\s*'traces'\s*=>\s*'trace:list',\s*\];/s",
            $console,
            'aliases() registry must be exactly the 3 registry aliases'
        );
    }

    public function testGateNumbersRefreshed(): void
    {
        $this->assertStringContainsString('23.279 tests / 45.260 assertions', $this->read('COVERAGE.md'));
        $this->assertStringNotContainsString('22.462 tests / 41.090 assertions', $this->read('COVERAGE.md'));
        $this->assertStringContainsString('23,279 tests / 45,260 assertions', $this->read('KNOWN_ISSUES.md'));
        $this->assertStringContainsString('22,940 tests', $this->read('V1_STATUS.md'));
        $this->assertStringNotContainsString('21,326 tests', $this->read('V1_STATUS.md'));
    }

    public function testKnownIssuesLineCount(): void
    {
        $issues = $this->read('KNOWN_ISSUES.md');
        $this->assertStringNotContainsString('under 25k lines', $issues);
        $this->assertStringContainsString('66,057', $issues);
    }

    public function testMigrationPolicyStatesSemverAndExperimentalExemption(): void
    {
        $migration = $this->read('MIGRATION.md');
        $this->assertStringNotContainsString('full backward compatibility', $migration);
        $this->assertStringContainsString('semver', strtolower($migration));
        $this->assertStringContainsString('experimental', strtolower($migration));
        $this->assertStringContainsString('v1.6 (Current)', $migration);
    }

    public function testDocsIndexVersion(): void
    {
        $index = $this->read('docs/INDEX.md');
        $this->assertStringContainsString('Documentation version: 1.6', $index);
        $this->assertStringNotContainsString('Documentation version: 1.0', $index);
        $this->assertStringContainsString('api/Model.md', $index);
    }

    public function testPerformanceDocReMeasured(): void
    {
        $perf = $this->read('docs/PERFORMANCE.md');
        $this->assertStringContainsString('PHP 8.4.28', $perf);
        $this->assertStringContainsString('30 Nov 2026', $perf);
        $this->assertStringContainsString('85–120 ms', $perf);
        $this->assertStringNotContainsString('App boot + dispatch:    0.87ms', $perf);
        $this->assertStringNotContainsString('522,459 ops/s', $perf);
    }

    public function testBehaviourDocsExist(): void
    {
        $db = $this->read('docs/DATABASE.md');
        $this->assertStringContainsString('Relation-count conditions', $db);
        $this->assertStringContainsString('Unsupported SQL operator', $db);

        $security = $this->read('docs/SECURITY.md');
        $this->assertStringContainsString('Session Cookie', $security);
        $this->assertStringContainsString('scheme-based', $security);
        $this->assertStringContainsString('Proxy Environment', $security);

        $arch = $this->read('docs/ARCHITECTURE.md');
        $this->assertStringContainsString('withoutOverlapping', $arch);
        $this->assertStringContainsString('finally', $arch);
        $this->assertStringContainsString('S3 `exists()`', $arch);
    }
}
