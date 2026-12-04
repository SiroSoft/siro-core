<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\UploadedFile;

/**
 * Lane B coverage: UploadedFile accessors, invalid-file paths, size
 * parsing and filename generation.
 *
 * NOTE: is_uploaded_file() is always false under CLI, so every path
 * that requires a genuinely uploaded file (store() success, isImage()/
 * isPdf() true branches, finfo MIME detection, hash()) cannot be
 * exercised by a CLI unit test; those lines are documented in the
 * lane report instead of faked.
 */
final class CoverageCoreUploadedFileTest extends TestCase
{
    private string $tmpFile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpFile = tempnam(sys_get_temp_dir(), 'covb_up_');
        file_put_contents($this->tmpFile, 'hello');
    }

    protected function tearDown(): void
    {
        if (is_file($this->tmpFile)) {
            unlink($this->tmpFile);
        }
        parent::tearDown();
    }

    /** @param array<string, string|int> $file */
    private function makeFile(array $file): UploadedFile
    {
        return new UploadedFile($file);
    }

    private static function invokePrivate(UploadedFile $file, string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod(UploadedFile::class, $method);
        $m->setAccessible(true);
        return $m->invoke($file, ...$args);
    }

    public function testConstructorDefaults(): void
    {
        $file = $this->makeFile([]);
        $this->assertSame('', $file->getPathname());
        $this->assertSame('', $file->getClientOriginalName());
        $this->assertSame('', $file->getClientOriginalExtension());
        $this->assertSame('', $file->getMimeType());
        $this->assertSame(0, $file->getSize());
        $this->assertSame(UPLOAD_ERR_NO_FILE, $file->getError());
        $this->assertFalse($file->isValid());
    }

    public function testAccessors(): void
    {
        $file = $this->makeFile([
            'tmp_name' => $this->tmpFile,
            'name' => 'Photo.JPG',
            'type' => 'image/jpeg',
            'size' => 5,
            'error' => UPLOAD_ERR_OK,
        ]);
        $this->assertSame($this->tmpFile, $file->getPathname());
        $this->assertSame('Photo.JPG', $file->getClientOriginalName());
        $this->assertSame('jpg', $file->getClientOriginalExtension());
        // Not a real upload under CLI, so the claimed MIME is returned.
        $this->assertSame('image/jpeg', $file->getMimeType());
        $this->assertSame(5, $file->getSize());
        $this->assertSame(UPLOAD_ERR_OK, $file->getError());
        $this->assertFalse($file->isValid());
        $this->assertSame('jpg', $file->extension());
        $this->assertSame('Photo', $file->name());
    }

    public function testNameAndExtensionEdgeCases(): void
    {
        $file = $this->makeFile(['name' => 'archive.tar.gz']);
        $this->assertSame('gz', $file->extension());
        $this->assertSame('archive.tar', $file->name());

        $plain = $this->makeFile(['name' => 'README']);
        $this->assertSame('', $plain->extension());
        $this->assertSame('README', $plain->name());

        $empty = $this->makeFile(['name' => '']);
        $this->assertSame('', $empty->name());
    }

    public function testStoreThrowsForInvalidFile(): void
    {
        $file = $this->makeFile([
            'tmp_name' => $this->tmpFile,
            'name' => 'a.txt',
            'type' => 'text/plain',
            'size' => 5,
            'error' => UPLOAD_ERR_OK,
        ]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot store an invalid uploaded file.');
        $file->store('uploads');
    }

    public function testStoreAsDelegatesToStore(): void
    {
        $file = $this->makeFile(['name' => 'a.txt']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot store an invalid uploaded file.');
        $file->storeAs('uploads', 'a.txt');
    }

    public function testIsImageAndIsPdfFalseForInvalidFile(): void
    {
        $image = $this->makeFile([
            'tmp_name' => $this->tmpFile,
            'name' => 'a.png',
            'type' => 'image/png',
            'size' => 5,
            'error' => UPLOAD_ERR_OK,
        ]);
        $this->assertFalse($image->isImage());
        $this->assertFalse($image->isPdf());

        $pdf = $this->makeFile([
            'tmp_name' => $this->tmpFile,
            'name' => 'a.pdf',
            'type' => 'application/pdf',
            'size' => 5,
            'error' => UPLOAD_ERR_OK,
        ]);
        $this->assertFalse($pdf->isImage());
        $this->assertFalse($pdf->isPdf());
    }

    public function testHashReturnsNullForInvalidFile(): void
    {
        $file = $this->makeFile([
            'tmp_name' => $this->tmpFile,
            'name' => 'a.txt',
            'type' => 'text/plain',
            'size' => 5,
            'error' => UPLOAD_ERR_OK,
        ]);
        $this->assertNull($file->hash());
    }

    public function testMaxSizeIsMinOfIniLimits(): void
    {
        // php.ini in this environment: upload_max_filesize=2M, post_max_size=8M.
        $this->assertSame(2 * 1024 * 1024, UploadedFile::maxSize());
    }

    public function testParseIniSizeUnits(): void
    {
        $parse = static function (string $v): int {
            $result = self::invokeStatic('parseIniSize', $v);
            \PHPUnit\Framework\Assert::assertIsInt($result);
            return $result;
        };
        $this->assertSame(2 * 1024 * 1024 * 1024, $parse('2G'));
        $this->assertSame(8 * 1024 * 1024, $parse('8M'));
        $this->assertSame(512 * 1024, $parse('512K'));
        $this->assertSame(1024, $parse('1024'));
        $this->assertSame(0, $parse(''));
        $this->assertSame(4 * 1024 * 1024, $parse(' 4M '));
        $this->assertSame(3 * 1024 * 1024, $parse('3m'));
    }

    private static function invokeStatic(string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod(UploadedFile::class, $method);
        $m->setAccessible(true);
        return $m->invoke(null, ...$args);
    }

    public function testGenerateFilenameKeepsKnownExtension(): void
    {
        $file = $this->makeFile(['name' => 'photo.jpg', 'type' => 'image/jpeg']);
        $name = self::invokePrivate($file, 'generateFilename');
        $this->assertIsString($name);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.jpg$/', $name);
    }

    public function testGenerateFilenameFallsBackToMimeExtension(): void
    {
        $file = $this->makeFile(['name' => 'file.xyz', 'type' => 'image/png']);
        $name = self::invokePrivate($file, 'generateFilename');
        $this->assertIsString($name);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.png$/', $name);
    }

    public function testGenerateFilenameFallsBackToBin(): void
    {
        $file = $this->makeFile(['name' => 'file.xyz', 'type' => 'application/octet-stream']);
        $name = self::invokePrivate($file, 'generateFilename');
        $this->assertIsString($name);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}\.bin$/', $name);
    }

    public function testGenerateFilenameWithoutExtension(): void
    {
        $file = $this->makeFile(['name' => 'noext', 'type' => '']);
        $name = self::invokePrivate($file, 'generateFilename');
        $this->assertIsString($name);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $name);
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
