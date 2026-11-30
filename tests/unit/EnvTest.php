<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Env;

final class EnvTest extends TestCase
{
    private array $envBackup;

    protected function setUp(): void
    {
        $this->envBackup = $_ENV;
        $_ENV = [];
        Env::reset();
    }

    protected function tearDown(): void
    {
        $_ENV = $this->envBackup;
    }

    public function testLoadParsesSimpleKeyValue(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, 'APP_NAME=Siro');
        Env::load($file);
        $this->assertEquals('Siro', Env::get('APP_NAME'));
        unlink($file);
    }

    public function testLoadSkipsComments(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, "# comment\nKEY=value");
        Env::load($file);
        $this->assertEquals('value', Env::get('KEY'));
        unlink($file);
    }

    public function testLoadHandlesQuotedValues(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, 'APP_NAME="Siro API"');
        Env::load($file);
        $this->assertEquals('Siro API', Env::get('APP_NAME'));
        unlink($file);
    }

    public function testLoadHandlesSingleQuotedValues(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, "KEY='value 123'");
        Env::load($file);
        $this->assertEquals('value 123', Env::get('KEY'));
        unlink($file);
    }

    public function testLoadSkipsEmptyLines(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, "\n\nKEY=val\n\n");
        Env::load($file);
        $this->assertEquals('val', Env::get('KEY'));
        unlink($file);
    }

    public function testLoadHandlesEqualsInValue(): void
    {
        // Post-v1.6.1 (M18): JWT_SECRET is set in the real test env
        // (bootstrap placeholder), so a .env value for it no longer wins.
        // The equals-in-value parsing is exercised with a fresh key.
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, 'EQUALS_TEST=abc=def');
        Env::load($file);
        $this->assertEquals('abc=def', Env::get('EQUALS_TEST'));
        unlink($file);
    }

    public function testGetReturnsNullForMissing(): void
    {
        $this->assertNull(Env::get('NONEXISTENT'));
    }

    public function testGetReturnsDefaultForMissing(): void
    {
        $this->assertEquals('default', Env::get('NONEXISTENT', 'default'));
    }

    public function testBoolReturnsTrueForTruthyValues(): void
    {
        $_ENV['TEST_BOOL'] = 'true';
        $this->assertTrue(Env::bool('TEST_BOOL'));
    }

    public function testBoolReturnsFalseForFalsyValues(): void
    {
        $_ENV['TEST_BOOL'] = 'false';
        $this->assertFalse(Env::bool('TEST_BOOL'));
    }

    public function testBoolReturnsDefaultForMissing(): void
    {
        $this->assertTrue(Env::bool('NONEXISTENT', true));
        $this->assertFalse(Env::bool('NONEXISTENT', false));
    }

    public function testBoolHandlesOne(): void
    {
        $_ENV['TEST'] = '1';
        $this->assertTrue(Env::bool('TEST'));
    }

    public function testBoolHandlesZero(): void
    {
        $_ENV['TEST'] = '0';
        $this->assertFalse(Env::bool('TEST'));
    }

    public function testLoadReturnsEarlyIfAlreadyLoaded(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, "KEY1=first\nKEY2=second");
        Env::load($file);
        $this->assertEquals('first', Env::get('KEY1'));
        unlink($file);
    }

    public function testLoadReturnsEarlyForMissingFile(): void
    {
        Env::load('/nonexistent/.env');
        $this->assertNull(Env::get('ANYTHING'));
    }

    public function testLoadWithEmptyFile(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, '');
        Env::load($file);
        $this->assertNull(Env::get('ANY'));
        unlink($file);
    }

    public function testLoadWithOnlyComments(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, "# just a comment\n# another");
        Env::load($file);
        $this->assertNull(Env::get('ANY'));
        unlink($file);
    }

    public function testBoolWithYesReturnsTrue(): void
    {
        $_ENV['FLAG'] = 'yes';
        $this->assertTrue(Env::bool('FLAG'));
    }

    public function testGetReturnsFromEnv(): void
    {
        $_ENV['MY_VAR'] = 'my_value';
        $this->assertEquals('my_value', Env::get('MY_VAR'));
    }

    public function testLoadMultipleVars(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, "A=1\nB=2\nC=3");
        Env::load($file);
        $this->assertEquals('1', Env::get('A'));
        $this->assertEquals('2', Env::get('B'));
        $this->assertEquals('3', Env::get('C'));
        unlink($file);
    }

    public function testCacheGeneratesPhpFile(): void
    {
        // Post-v1.6.1 (L12): the cache is always encrypted when APP_KEY is
        // valid — never plaintext. With a short/missing APP_KEY cache()
        // refuses (see Post161CoreTest).
        $originalAppKey = $_ENV['APP_KEY'] ?? '';
        $appKey = 'test_app_key_for_env_cache_32chars!!';
        $_ENV['APP_KEY'] = $appKey;
        putenv('APP_KEY=' . $appKey);

        $cacheDir = sys_get_temp_dir() . '/siro_env_test_' . uniqid();
        $envFile = $cacheDir . '/.env';
        @mkdir($cacheDir, 0777, true);
        file_put_contents($envFile, "APP_KEY={$appKey}\nCACHE_TEST=cached_value");

        Env::reset();
        Env::load($envFile);
        $result = Env::cache($envFile);

        $this->assertTrue($result);
        $cacheFile = $cacheDir . '/storage/framework/env.php';
        $this->assertFileExists($cacheFile);

        // Encrypted payload: the value must not appear in plaintext.
        $content = (string) file_get_contents($cacheFile);
        $this->assertStringNotContainsString('cached_value', $content);
        $loaded = json_decode(\Siro\Core\Encrypter::decrypt(substr($content, 14), $appKey), true);
        $this->assertIsArray($loaded);
        $this->assertSame('cached_value', $loaded['CACHE_TEST'] ?? null);

        if ($originalAppKey !== '') {
            $_ENV['APP_KEY'] = $originalAppKey;
            putenv('APP_KEY=' . $originalAppKey);
        }

        array_map('unlink', glob($cacheDir . '/storage/framework/*.php'));
        @rmdir($cacheDir . '/storage/framework');
        @rmdir($cacheDir . '/storage');
        @rmdir($cacheDir);
    }

    public function testClearCacheRemovesCacheFile(): void
    {
        $cacheDir = sys_get_temp_dir() . '/siro_clear_test';
        @mkdir($cacheDir . '/storage/framework', 0777, true);
        file_put_contents($cacheDir . '/storage/framework/env.php', '<?php return [];');
        file_put_contents($cacheDir . '/.env', 'KEY=val');

        Env::clearCache($cacheDir);
        $this->assertFileDoesNotExist($cacheDir . '/storage/framework/env.php');

        @rmdir($cacheDir . '/storage/framework');
        @rmdir($cacheDir . '/storage');
        @rmdir($cacheDir);
    }

    public function testIsLoadedAfterLoad(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, 'K=v');
        Env::load($file);
        $this->assertTrue(Env::isLoaded());
        unlink($file);
    }

    public function testResetClearsLoadedFlag(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, 'K=v');
        Env::load($file);
        $this->assertTrue(Env::isLoaded());
        Env::reset();
        $this->assertFalse(Env::isLoaded());
        unlink($file);
    }

    public function testInlineCommentAfterValueIsStripped(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, 'DB_CONNECTION=sqlite # Database engine: mysql, sqlite');
        Env::load($file);
        $this->assertSame('sqlite', Env::get('DB_CONNECTION'));
        unlink($file);
    }

    public function testInlineCommentWithTabsIsStripped(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, "CACHE_DRIVER=file\t\t# Cache driver: file, redis");
        Env::load($file);
        $this->assertSame('file', Env::get('CACHE_DRIVER'));
        unlink($file);
    }

    public function testHashInsideUnquotedValueIsPreserved(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, 'PASSWORD=pass#word');
        Env::load($file);
        $this->assertSame('pass#word', Env::get('PASSWORD'));
        unlink($file);
    }

    public function testHashInsideQuotedValueIsPreserved(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, 'SECRET="abc#def"');
        Env::load($file);
        $this->assertSame('abc#def', Env::get('SECRET'));
        unlink($file);
    }

    public function testInlineCommentAfterQuotedValueIsStripped(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, 'NAME="Siro API" # app name');
        Env::load($file);
        $this->assertSame('Siro API', Env::get('NAME'));
        unlink($file);
    }

    public function testHashAtValueStartIsComment(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'env');
        file_put_contents($file, 'EMPTY=#not-a-value');
        Env::load($file);
        $this->assertSame('', Env::get('EMPTY'));
        unlink($file);
    }
}
