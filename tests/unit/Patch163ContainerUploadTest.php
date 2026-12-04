<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Container;
use Siro\Core\UploadedFile;

/**
 * Backport proof for #133 (cherry-picked onto release/1.6.3): the tests the
 * fix changed lived in coverage-round files that do not exist on the v1.6.2
 * base, so they are ported here verbatim instead of pulling those files
 * (and their unrelated coverage tests) onto the branch.
 */
final class Patch163ContainerUploadTest extends TestCase
{
    private Container $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = new Container();
    }

    public function testResolveMaxDepthThrows(): void
    {
        // Build a 65-class chain CovLaneBChain0 -> ... -> CovLaneBChain64
        // so resolution exceeds MAX_RESOLVE_DEPTH (64) without any cycle.
        $code = '';
        for ($i = 64; $i >= 0; $i--) {
            $next = $i === 64
                ? ''
                : 'public function __construct(public \\Siro\\Core\\Tests\\CoverageCore\\CovLaneBChain'
                . ($i + 1) . ' $next) {}';
            $code .= 'final class CovLaneBChain' . $i . ' { ' . $next . ' } ';
        }
        eval('namespace Siro\\Core\\Tests\\CoverageCore; ' . $code);
        $this->expectException(\RuntimeException::class);
        // The message must show the real depth number (64), not the
        // uninterpolated '{self::MAX_RESOLVE_DEPTH}' placeholder.
        $this->expectExceptionMessage('Maximum resolution depth (64) exceeded');
        $this->c->make('Siro\\Core\\Tests\\CoverageCore\\CovLaneBChain0');
    }

    /** @param array<string, string|int> $file */
    private static function mimeMatches(array $file): bool
    {
        $result = self::invokePrivate(
            new UploadedFile($file),
            'mimeMatchesExtension',
            ['image/jpeg', 'image/png', 'image/gif', 'image/webp']
        );
        \PHPUnit\Framework\Assert::assertIsBool($result);
        return $result;
    }

    private static function invokePrivate(UploadedFile $file, string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod(UploadedFile::class, $method);
        $m->setAccessible(true);
        return $m->invoke($file, ...$args);
    }

    public function testMimeMatchesExtension(): void
    {
        $match = self::mimeMatches(...);
        $this->assertTrue($match(['name' => 'a.png', 'type' => 'image/png']));
        $this->assertTrue($match(['name' => 'a.jpg', 'type' => 'image/jpeg']));
        // 'image/jpg' is a MIME_MAP alias for jpeg, but it is not in the
        // caller's allow-list, so the allow-list check rejects it — the same
        // strictness isImage() itself applies downstream.
        $this->assertFalse($match(['name' => 'a.jpeg', 'type' => 'image/jpg']));
        $this->assertFalse($match(['name' => 'a.png', 'type' => 'image/jpeg']));
        $this->assertFalse($match(['name' => 'a.unknown', 'type' => 'image/png']));
        $this->assertFalse($match(['name' => 'a', 'type' => 'image/png']));
        $this->assertFalse($match(['name' => 'a.pdf', 'type' => 'image/png']));
        // The $allowedMimes argument IS consulted: a consistent pair whose
        // MIME is not in the allow-list must return false.
        $this->assertFalse($match(['name' => 'a.pdf', 'type' => 'application/pdf']));
    }

    public function testMimeMatchesExtensionHonoursAllowList(): void
    {
        $pdf = self::invokePrivate(
            new UploadedFile(['name' => 'a.pdf', 'type' => 'application/pdf']),
            'mimeMatchesExtension',
            ['application/pdf']
        );
        $this->assertTrue($pdf);
    }
}
