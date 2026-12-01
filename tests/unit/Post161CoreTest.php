<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Siro\Core\Database;
use Siro\Core\DB\QueryBuilder;
use Siro\Core\Encrypter;
use Siro\Core\Env;
use Siro\Core\Model;

/**
 * Post-v1.6.1 core-lane regressions (base af26606f).
 *
 * M14   — model `array`/`object` casts must JSON-encode on write and
 *         round-trip through SQLite (previously stored literal "Array" /
 *         fatalled on objects).
 * L14-1 — where('id', [1, 2]) must throw InvalidArgumentException
 *         (previously stringified to "Array", bound, returned []).
 * M18   — real server env must win over .env file values.
 * L12   — env cache must never contain pattern-matched sensitive keys in
 *         plaintext, and must refuse (throw) when APP_KEY is too short to
 *         encrypt instead of writing a plaintext cache.
 * R3C-N8 — Env::cache($envFile) documents + locks its contract: the
 *         argument is the .env file; the cache is written to
 *         dirname($envFile)/storage/framework/env.php (the location
 *         Env::load() reads), never to the argument itself.
 */
final class Post161CoreTest extends TestCase
{
    private const APP_KEY_32 = 'post161_test_app_key_32_chars_long!';

    private string $dir = '';
    private string $envFile = '';

    /** @var array<string, string|false> putenv values seen before this test touched them. */
    private array $putenvBackup = [];

    /** @var array<string, mixed> */
    private array $envBackup = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->envBackup = $_ENV;
        Env::reset();
        Database::purgeAll();
        Database::configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'charset' => 'utf8mb4',
            'slow_query_threshold' => 500,
        ]);
        Database::execute('CREATE TABLE post161_items (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT,
            meta TEXT,
            props TEXT,
            created_at TEXT,
            updated_at TEXT
        )');
        Post161ItemModel::resetStatic();

        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_post161_' . uniqid('', true);
        $this->envFile = $this->dir . DIRECTORY_SEPARATOR . '.env';
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->putenvBackup as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
        $_ENV = $this->envBackup;
        Env::reset();
        Database::purgeAll();
        if ($this->dir !== '' && is_dir($this->dir)) {
            $this->rmDir($this->dir);
        }
        parent::tearDown();
    }

    private function rmDir(string $dir): void
    {
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->rmDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /** Set a real-environment variable (putenv + $_ENV), remembering the old value. */
    private function setRealEnv(string $key, string $value): void
    {
        if (!array_key_exists($key, $this->putenvBackup)) {
            $this->putenvBackup[$key] = getenv($key);
        }
        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
    }

    /** Unset a real-environment variable, remembering the old value. */
    private function unsetRealEnv(string $key): void
    {
        if (!array_key_exists($key, $this->putenvBackup)) {
            $this->putenvBackup[$key] = getenv($key);
        }
        putenv($key);
        unset($_ENV[$key]);
    }

    private function cacheFile(): string
    {
        return $this->dir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR
            . 'framework' . DIRECTORY_SEPARATOR . 'env.php';
    }

    /** @return array<string, mixed> Decrypted contents of the cache file. */
    private function readDecryptedCache(): array
    {
        $raw = substr((string) file_get_contents($this->cacheFile()), strlen('<?php exit; ?>'));
        $decrypted = Encrypter::decrypt($raw, self::APP_KEY_32);
        $decoded = json_decode($decrypted, true);
        $this->assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    // ---- M14: array/object casts ----

    #[DataProvider('arrayWriteCases')]
    public function testM14ArrayCastWriteMatrix(mixed $value, mixed $expected): void
    {
        $m = new Post161ItemModel();
        $ref = new \ReflectionMethod($m, 'castForDatabase');
        $ref->setAccessible(true);
        $out = $ref->invoke($m, ['meta' => $value]);
        $this->assertSame($expected, $out['meta']);
    }

    /** @return array<string, array{0: mixed, 1: mixed}> */
    public static function arrayWriteCases(): array
    {
        return [
            'array encoded' => [['a' => 1], '{"a":1}'],
            'list encoded' => [[1, 2, 3], '[1,2,3]'],
            'object encoded' => [(object) ['a' => 1], '{"a":1}'],
            'valid json string kept as-is' => ['{"a":1}', '{"a":1}'],
            'plain string encoded as scalar' => ['hello', '"hello"'],
            'empty string encoded as scalar' => ['', '""'],
            'null stays null' => [null, null],
            'unencodable array falls back to []' => [['x' => INF], '[]'],
        ];
    }

    #[DataProvider('objectWriteCases')]
    public function testM14ObjectCastWriteMatrix(mixed $value, mixed $expected): void
    {
        $m = new Post161ItemModel();
        $ref = new \ReflectionMethod($m, 'castForDatabase');
        $ref->setAccessible(true);
        $out = $ref->invoke($m, ['props' => $value]);
        $this->assertSame($expected, $out['props']);
    }

    /** @return array<string, array{0: mixed, 1: mixed}> */
    public static function objectWriteCases(): array
    {
        $obj = new \stdClass();
        $obj->a = 1;
        $bad = new \stdClass();
        $bad->x = INF;
        return [
            'object encoded' => [$obj, '{"a":1}'],
            'array encoded' => [['a' => 1], '{"a":1}'],
            'valid json string kept as-is' => ['{"a":1}', '{"a":1}'],
            'plain string encoded as scalar' => ['hello', '"hello"'],
            'null stays null' => [null, null],
            'unencodable object falls back to {}' => [$bad, '{}'],
        ];
    }

    public function testM14ArrayCastRoundTrip(): void
    {
        $item = Post161ItemModel::create(['name' => 'A', 'meta' => ['a' => 1], 'props' => (object) ['b' => 2]]);
        $raw = Database::connection()->query('SELECT meta, props FROM post161_items WHERE id = ' . (int) $item->id)
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('{"a":1}', $raw['meta']);
        $this->assertSame('{"b":2}', $raw['props']);

        $found = Post161ItemModel::find($item->id);
        $this->assertNotNull($found);
        $this->assertSame(['a' => 1], $found->meta);
        $this->assertEquals((object) ['b' => 2], $found->props);
    }

    public function testM14ArrayCastRoundTripList(): void
    {
        $item = Post161ItemModel::create(['name' => 'B', 'meta' => [1, 2, 3], 'props' => (object) []]);
        $raw = Database::connection()->query('SELECT meta, props FROM post161_items WHERE id = ' . (int) $item->id)
            ->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('[1,2,3]', $raw['meta']);
        $this->assertSame('{}', $raw['props']);

        $found = Post161ItemModel::find($item->id);
        $this->assertNotNull($found);
        $this->assertSame([1, 2, 3], $found->meta);
        $this->assertEquals((object) [], $found->props);
    }

    public function testM14ArrayCastReadMatrix(): void
    {
        $m = new Post161ItemModel();
        $ref = new \ReflectionMethod($m, 'castAttribute');
        $ref->setAccessible(true);
        $this->assertSame(['a' => 1], $ref->invoke($m, 'meta', '{"a":1}'));
        $this->assertSame([1, 2], $ref->invoke($m, 'meta', '[1,2]'));
        $this->assertSame([], $ref->invoke($m, 'meta', 'not-json{'));
        $this->assertNull($ref->invoke($m, 'meta', null));
    }

    public function testM14ObjectCastReadMatrix(): void
    {
        $m = new Post161ItemModel();
        $ref = new \ReflectionMethod($m, 'castAttribute');
        $ref->setAccessible(true);
        $this->assertEquals((object) ['a' => 1], $ref->invoke($m, 'props', '{"a":1}'));
        $this->assertNull($ref->invoke($m, 'props', 'not-json{'));
        $this->assertNull($ref->invoke($m, 'props', null));
    }

    // ---- L14-1: array value in where() throws ----

    public function testL141WhereArrayValueThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/whereIn/');
        (new QueryBuilder('users'))->where('id', [1, 2]);
    }

    public function testL141WhereArrayValueWithOperatorThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new QueryBuilder('users'))->where('id', '=', [1, 2]);
    }

    public function testL141OrWhereArrayValueThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new QueryBuilder('users'))->where('id', 1)->orWhere('id', [3, 4]);
    }

    public function testL141WhereScalarStillWorks(): void
    {
        $sql = (new QueryBuilder('users'))->where('id', 1)->toSql();
        $this->assertStringContainsString('`id` = :w_0', $sql);
    }

    public function testL141WhereInStillWorks(): void
    {
        $sql = (new QueryBuilder('users'))->whereIn('id', [1, 2])->toSql();
        $this->assertStringContainsString('IN', $sql);
    }

    // ---- M18: real env wins over .env ----

    public function testM18RealEnvWinsOverEnvFile(): void
    {
        $this->setRealEnv('POST161_REAL', 'real-value');
        file_put_contents($this->envFile, "POST161_REAL=file-value\nPOST161_ONLY=file-only\n");
        Env::load($this->envFile);
        $this->assertSame('real-value', Env::get('POST161_REAL'));
        $this->assertSame('file-only', Env::get('POST161_ONLY'));
    }

    public function testM18LaterEnvFileStillOverridesEarlier(): void
    {
        // Priority-chain semantics must survive: .env.local overrides .env
        // for keys that are NOT in the real environment.
        file_put_contents($this->envFile, "POST161_CHAIN=base\n");
        file_put_contents($this->dir . DIRECTORY_SEPARATOR . '.env.local', "POST161_CHAIN=local\n");
        Env::load($this->envFile);
        $this->assertSame('local', Env::get('POST161_CHAIN'));
    }

    public function testM18CachedValuesDoNotOverrideRealEnv(): void
    {
        $this->setRealEnv('APP_KEY', self::APP_KEY_32);
        // Build the cache file by hand (as a previous boot would have):
        // the cached value for POST161_CACHEK must not win over real env,
        // while a key that exists only in the cache must still load.
        // NOTE: the .env here deliberately does NOT contain POST161_CACHEK
        // — on the cache path load() restores non-sensitive keys from the
        // cache, not from .env.
        file_put_contents($this->envFile, "APP_KEY=" . self::APP_KEY_32 . "\n");
        $payload = Encrypter::encrypt(
            json_encode(['POST161_CACHEK' => 'file-value', 'POST161_CACHED_ONLY' => 'cached-only']),
            self::APP_KEY_32
        );
        $cacheDir = $this->dir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'framework';
        mkdir($cacheDir, 0777, true);
        file_put_contents($cacheDir . DIRECTORY_SEPARATOR . 'env.php', '<?php exit; ?>' . $payload . PHP_EOL);
        // Cache must be at least as new as .env for load() to use it.
        touch($cacheDir . DIRECTORY_SEPARATOR . 'env.php', time() + 5);

        $this->setRealEnv('POST161_CACHEK', 'real-value');
        Env::load($this->envFile);
        $this->assertSame('real-value', Env::get('POST161_CACHEK'));
        $this->assertSame('cached-only', Env::get('POST161_CACHED_ONLY'));
    }

    // ---- L12: env cache sensitivity + short-key refusal ----

    public function testL12CacheRefusesShortAppKey(): void
    {
        $this->setRealEnv('APP_KEY', 'short');
        file_put_contents($this->envFile, "FOO=bar\n");
        Env::load($this->envFile);

        $thrown = false;
        try {
            Env::cache($this->envFile);
        } catch (\RuntimeException) {
            $thrown = true;
        }
        $this->assertTrue($thrown, 'Env::cache() must refuse to write a cache with a short APP_KEY');
        $this->assertFileDoesNotExist($this->cacheFile());
    }

    public function testL12CacheExcludesPatternMatchedSensitiveKeys(): void
    {
        $this->setRealEnv('APP_KEY', self::APP_KEY_32);
        file_put_contents($this->envFile, implode("\n", [
            'NORMAL_KEEP=keep-me',
            'DATABASE_URL=mysql://user:pass@host/db',
            'MY_PASSWORD=hunter2',
            'SOME_TOKEN=tok-123',
            'PUBLIC_URL=https://example.com',
            'REDIS_URL=redis://h:6379',
            'CUSTOM_API_KEY=key-123',
            'MY_SECRET_VALUE=s3cr3t',
        ]) . "\n");
        Env::load($this->envFile);
        $this->assertTrue(Env::cache($this->envFile));

        $cached = $this->readDecryptedCache();
        $this->assertSame('keep-me', $cached['NORMAL_KEEP'] ?? null);
        foreach (
            [
            'DATABASE_URL',
            'MY_PASSWORD',
            'SOME_TOKEN',
            'PUBLIC_URL',
            'REDIS_URL',
            'CUSTOM_API_KEY',
            'MY_SECRET_VALUE',
            ] as $leaky
        ) {
            $this->assertArrayNotHasKey($leaky, $cached, "{$leaky} must never be cached");
        }
    }

    public function testL12FilteredCacheStillLoads(): void
    {
        $this->setRealEnv('APP_KEY', self::APP_KEY_32);
        file_put_contents(
            $this->envFile,
            "APP_KEY=" . self::APP_KEY_32 . "\nNORMAL_KEEP=keep-me\nDATABASE_URL=mysql://user:pass@host/db\n"
        );
        Env::load($this->envFile);
        $this->assertTrue(Env::cache($this->envFile));

        Env::reset();
        Env::load($this->envFile);
        // Non-sensitive key comes from the cache; the sensitive key is
        // re-read from .env (it was never cached).
        $this->assertSame('keep-me', Env::get('NORMAL_KEEP'));
        $this->assertSame('mysql://user:pass@host/db', Env::get('DATABASE_URL'));
    }

    // ---- R3C-N8: cache() contract — argument is the .env file ----

    public function testR3CN8CacheWritesToDerivedLocationNotToPassedPath(): void
    {
        $this->setRealEnv('APP_KEY', self::APP_KEY_32);
        $original = "NORMAL_KEEP=keep-me\n";
        file_put_contents($this->envFile, $original);
        Env::load($this->envFile);

        $this->assertTrue(Env::cache($this->envFile));
        $this->assertFileExists($this->cacheFile());
        // The .env file itself must be untouched: cache() never writes to $path.
        $this->assertSame($original, file_get_contents($this->envFile));
    }
}

final class Post161ItemModel extends Model
{
    protected string $table = 'post161_items';

    /** @var array<int, string> */
    protected array $fillable = ['name', 'meta', 'props'];

    /** @var array<string, string> */
    protected array $casts = ['meta' => 'array', 'props' => 'object'];

    public static function resetStatic(): void
    {
        $ref = new \ReflectionClass(self::class);
        $prop = $ref->getProperty('identityMap');
        $prop->setAccessible(true);
        $prop->setValue(null, []);
    }
}
