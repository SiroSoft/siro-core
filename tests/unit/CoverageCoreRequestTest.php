<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\MalformedBodyException;
use Siro\Core\Request;
use Siro\Core\UploadedFile;
use Siro\Core\ValidationException;

/**
 * Lane B coverage: Request fromGlobals() branches (size limits,
 * multipart, JSON bodies), validate()/validateFile(), typed helpers,
 * IP resolution and header parsing.
 */
final class CoverageCoreRequestTest extends TestCase
{
    /** @var array<mixed> */
    private array $savedServer = [];
    /** @var array<mixed> */
    private array $savedGet = [];
    /** @var array<mixed> */
    private array $savedPost = [];
    /** @var array<mixed> */
    private array $savedFiles = [];
    /** @var array<string, string|null> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedServer = $_SERVER;
        $this->savedGet = $_GET;
        $this->savedPost = $_POST;
        $this->savedFiles = $_FILES;
        foreach (['MAX_BODY_SIZE_MB', 'APP_TRUSTED_PROXIES'] as $key) {
            $value = $_ENV[$key] ?? null;
            $this->savedEnv[$key] = is_scalar($value) ? (string) $value : null;
        }
        Request::resetCache();
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
        $_GET = $this->savedGet;
        $_POST = $this->savedPost;
        $_FILES = $this->savedFiles;
        foreach ($this->savedEnv as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $value;
                putenv($key . '=' . $value);
            }
        }
        Request::resetCache();
        parent::tearDown();
    }

    private static function setRawBodyCache(?string $value): void
    {
        $prop = new \ReflectionProperty(Request::class, 'rawBodyCache');
        $prop->setAccessible(true);
        $prop->setValue(null, $value);
    }

    /**
     * @param array<string, mixed> $get
     * @param array<string, mixed> $post
     * @param array<string, mixed> $files
     * @param array<string, string> $server
     */
    private static function setGlobals(
        string $method = 'GET',
        string $uri = '/',
        array $get = [],
        array $post = [],
        array $files = [],
        array $server = []
    ): void {
        $_SERVER = array_merge([
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $uri,
            'REMOTE_ADDR' => '127.0.0.1',
        ], $server);
        $_GET = $get;
        $_POST = $post;
        $_FILES = $files;
    }

    // ── rawBody cache ───────────────────────────────────────────────

    public function testRawBodyCacheHitAndReset(): void
    {
        $this->assertNull(Request::getRawBodyCache());
        self::setRawBodyCache('cached-body');
        $this->assertSame('cached-body', Request::rawBody());
        $this->assertSame('cached-body', Request::getRawBodyCache());
        Request::resetCache();
        $this->assertNull(Request::getRawBodyCache());
        // In CLI php://input is empty.
        $this->assertSame('', Request::rawBody());
    }

    // ── fromGlobals: size limits ────────────────────────────────────

    public function testFromGlobalsContentLengthTooLarge(): void
    {
        self::setGlobals('POST', '/upload', [], [], [], ['CONTENT_LENGTH' => (string) (3 * 1024 * 1024)]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Request body too large (max 2MB)');
        Request::fromGlobals();
    }

    public function testFromGlobalsActualBodyTooLarge(): void
    {
        self::setRawBodyCache(str_repeat('x', 3 * 1024 * 1024));
        self::setGlobals('POST', '/api');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Request body too large (max 2MB)');
        Request::fromGlobals();
    }

    // ── fromGlobals: multipart / form / JSON ────────────────────────

    public function testFromGlobalsMultipartParsesFiles(): void
    {
        self::setGlobals('POST', '/upload', [], ['title' => 'hi'], [
            'avatar' => [
                'name' => 'a.png', 'type' => 'image/png', 'tmp_name' => '/tmp/z', 'error' => 0, 'size' => 5,
            ],
            'empty' => [
                'name' => 'e.png', 'type' => 'image/png', 'tmp_name' => '', 'error' => UPLOAD_ERR_NO_FILE,
                'size' => 0,
            ],
            'weird' => 'not-an-array',
            'notmp' => ['name' => 'x'],
            'photos' => [
                'name' => ['a.jpg', 'b.jpg'],
                'type' => ['image/jpeg', 'image/jpeg'],
                'tmp_name' => ['/tmp/p0', '/tmp/p1'],
                'error' => [0, UPLOAD_ERR_NO_FILE],
                'size' => [10, 0],
            ],
        ], ['CONTENT_TYPE' => 'multipart/form-data; boundary=----x']);
        $req = Request::fromGlobals();
        $this->assertSame(['title' => 'hi'], $req->body());
        $this->assertInstanceOf(UploadedFile::class, $req->file('avatar'));
        $this->assertInstanceOf(UploadedFile::class, $req->file('photos.0'));
        $this->assertNull($req->file('photos.1'));
        $this->assertNull($req->file('empty'));
        $this->assertNull($req->file('weird'));
        $this->assertNull($req->file('notmp'));
        $this->assertSame(['avatar', 'photos.0'], array_keys($req->allFiles()));
        // Uploaded files are never valid under CLI (is_uploaded_file).
        $this->assertFalse($req->hasFile('avatar'));
    }

    public function testFromGlobalsFormPostAndDelete(): void
    {
        self::setGlobals('POST', '/form', [], ['a' => '1']);
        $this->assertSame(['a' => '1'], Request::fromGlobals()->body());

        self::setGlobals('DELETE', '/form', [], ['a' => '2']);
        $this->assertSame(['a' => '2'], Request::fromGlobals()->body());
    }

    public function testFromGlobalsJsonBody(): void
    {
        self::setRawBodyCache('{"a":1}');
        self::setGlobals('POST', '/api');
        $req = Request::fromGlobals();
        $this->assertSame(['a' => 1], $req->body());
        $this->assertFalse($req->bodyParseFailed());
    }

    public function testFromGlobalsScalarJsonBodyIsIgnored(): void
    {
        self::setRawBodyCache('123');
        self::setGlobals('POST', '/api');
        $req = Request::fromGlobals();
        $this->assertSame([], $req->body());
        $this->assertFalse($req->bodyParseFailed());
    }

    public function testFromGlobalsMalformedJsonSetsFlag(): void
    {
        self::setRawBodyCache('{bad json');
        self::setGlobals('POST', '/api');
        $req = Request::fromGlobals();
        $this->assertSame([], $req->body());
        $this->assertTrue($req->bodyParseFailed());
    }

    public function testFromGlobalsEmptyBody(): void
    {
        self::setGlobals('GET', '/x', ['q' => '1']);
        $req = Request::fromGlobals();
        $this->assertSame(['q' => '1'], $req->query());
        $this->assertSame([], $req->body());
        $this->assertSame('127.0.0.1', $req->ip());
    }

    // ── validate / validated ────────────────────────────────────────

    public function testValidateSuccessAndValidatedAlias(): void
    {
        $req = new Request('POST', '/', [], [], ['name' => 'x', 'age' => 3]);
        $this->assertSame(['name' => 'x'], $req->validate(['name' => 'required']));
        $this->assertSame(['name' => 'x'], $req->validated(['name' => 'required']));
    }

    public function testValidateFailureThrows(): void
    {
        $req = new Request('POST', '/', [], [], []);
        try {
            $req->validate(['name' => 'required']);
            $this->fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('name', $e->errors());
        }
    }

    public function testValidateMalformedBodyThrows(): void
    {
        $req = new Request('POST', '/', [], [], []);
        $req->setBodyParseFailed();
        $this->expectException(MalformedBodyException::class);
        $req->validate(['name' => 'required']);
    }

    // ── validateFile ────────────────────────────────────────────────

    /** @param array<string, string|int> $file */
    private function multipartWithFile(string $key, array $file): Request
    {
        self::setGlobals('POST', '/upload', [], [], [$key => $file], [
            'CONTENT_TYPE' => 'multipart/form-data; boundary=----x',
        ]);
        return Request::fromGlobals();
    }

    public function testValidateMergesUploadedFiles(): void
    {
        $req = $this->multipartWithFile('doc', [
            'name' => 'a.txt', 'type' => 'text/plain', 'tmp_name' => '/tmp/z', 'error' => 0, 'size' => 5,
        ]);
        $req->setParams([]);
        // validate() merges the uploaded file into the data it
        // validates, so it comes back under its key.
        $data = $req->validate(['doc' => 'required']);
        $this->assertInstanceOf(UploadedFile::class, $data['doc']);
    }

    public function testNormalizePathEmptyViaReflection(): void
    {
        $m = new \ReflectionMethod(Request::class, 'normalizePath');
        $m->setAccessible(true);
        $this->assertSame('/', $m->invoke(null, ''));
    }

    public function testValidateFileRequiredMissing(): void
    {
        self::setGlobals('POST', '/upload', [], [], [], ['CONTENT_TYPE' => 'multipart/form-data']);
        $req = Request::fromGlobals();
        try {
            $req->validateFile('doc', ['required']);
            $this->fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            $this->assertSame(['The file field is required.'], $e->errors()['doc']);
        }
        $this->assertNull($req->validateFile('doc', []));
    }

    public function testValidateFileImageAndPdfRulesFailForInvalidUpload(): void
    {
        $req = $this->multipartWithFile('avatar', [
            'name' => 'a.png', 'type' => 'image/png', 'tmp_name' => '/tmp/z', 'error' => 0, 'size' => 5,
        ]);
        foreach (['image' => 'must be an image', 'pdf' => 'must be a PDF'] as $rule => $fragment) {
            try {
                $req->validateFile('avatar', [$rule]);
                $this->fail("Expected ValidationException for rule {$rule}.");
            } catch (ValidationException $e) {
                $this->assertStringContainsString($fragment, (string) json_encode($e->errors()));
            }
        }
    }

    public function testValidateFileMaxRule(): void
    {
        $req = $this->multipartWithFile('doc', [
            'name' => 'a.txt', 'type' => 'text/plain', 'tmp_name' => '/tmp/z', 'error' => 0, 'size' => 5000,
        ]);
        try {
            $req->validateFile('doc', ['max:1']);
            $this->fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('less than 1 KB', (string) json_encode($e->errors()));
        }
        // Under the limit passes the max rule (other rules absent).
        $this->assertInstanceOf(UploadedFile::class, $req->validateFile('doc', ['max:100']));
    }

    public function testValidateFileExtensionsRule(): void
    {
        $req = $this->multipartWithFile('doc', [
            'name' => 'a.png', 'type' => 'image/png', 'tmp_name' => '/tmp/z', 'error' => 0, 'size' => 5,
        ]);
        try {
            $req->validateFile('doc', ['extensions:jpg,pdf']);
            $this->fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('jpg,pdf', (string) json_encode($e->errors()));
        }
    }

    public function testValidateFileMimeMismatch(): void
    {
        $req = $this->multipartWithFile('doc', [
            'name' => 'a.txt', 'type' => 'image/png', 'tmp_name' => '/tmp/z', 'error' => 0, 'size' => 5,
        ]);
        try {
            $req->validateFile('doc', []);
            $this->fail('Expected ValidationException.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(
                'does not match its content type',
                (string) json_encode($e->errors())
            );
        }
    }

    public function testValidateFileSuccess(): void
    {
        $req = $this->multipartWithFile('doc', [
            'name' => 'a.txt', 'type' => 'text/plain', 'tmp_name' => '/tmp/z', 'error' => 0, 'size' => 5,
        ]);
        $this->assertInstanceOf(UploadedFile::class, $req->validateFile('doc', []));
    }

    // ── typed helpers ───────────────────────────────────────────────

    public function testTypedHelpers(): void
    {
        $req = new Request('POST', '/x', ['p' => '9', 'q' => 'hi', 'bad' => 5], [], [
            'n' => '42',
            'nbad' => 'abc',
            's' => ['a'],
            'sint' => 123,
            'sstr' => ' x ',
            'b1' => true,
            'b2' => 'yes',
            'b3' => '1',
            'b4' => 'on',
            'b5' => 'no',
            'b6' => 0,
            'b7' => 1,
            'arr' => [1],
            'arrbad' => 'x',
            'f' => '1.5',
            'fbad' => 'x',
        ]);
        $this->assertSame(42, $req->int('n'));
        $this->assertSame(7, $req->int('nbad', 7));
        $this->assertSame(7, $req->int('missing', 7));
        $this->assertSame('', $req->string('s'));
        $this->assertSame('123', $req->string('sint'));
        $this->assertSame('x', $req->string('sstr'));
        $this->assertSame('d', $req->string('missing', 'd'));
        $this->assertTrue($req->bool('b1'));
        $this->assertTrue($req->bool('b2'));
        $this->assertTrue($req->bool('b3'));
        $this->assertTrue($req->bool('b4'));
        $this->assertFalse($req->bool('b5'));
        $this->assertFalse($req->bool('b6'));
        $this->assertTrue($req->bool('b7'));
        $this->assertFalse($req->bool('missing'));
        $this->assertSame([1], $req->array('arr'));
        $this->assertSame([], $req->array('arrbad'));
        $this->assertSame(1.5, $req->float('f'));
        $this->assertSame(2.5, $req->float('fbad', 2.5));
        $this->assertSame(9, $req->queryInt('p'));
        $this->assertSame(4, $req->queryInt('missing', 4));
        $this->assertSame('hi', $req->queryString('q'));
        $this->assertSame('', $req->queryString('bad'));
        $this->assertSame('d', $req->queryString('missing', 'd'));
    }

    // ── normalizePath / IP resolution / headers ─────────────────────

    public function testNormalizePathViaFromGlobals(): void
    {
        foreach (['//' => '/', '/.' => '/', '' => '/', '/users/%00' => '/users', '/a/b/' => '/a/b'] as $uri => $path) {
            self::setGlobals('GET', $uri);
            $this->assertSame($path, Request::fromGlobals()->path(), "URI {$uri}");
        }
    }

    public function testResolveClientIp(): void
    {
        self::setGlobals('GET', '/', [], [], [], ['REMOTE_ADDR' => '1.2.3.4']);
        $this->assertSame('1.2.3.4', Request::fromGlobals()->ip());

        self::setGlobals('GET', '/', [], [], [], ['REMOTE_ADDR' => 'bogus']);
        $this->assertSame('0.0.0.0', Request::fromGlobals()->ip());

        $server = $_SERVER;
        unset($server['REMOTE_ADDR']);
        self::setGlobals('GET', '/');
        $_SERVER = $server;
        $this->assertSame('0.0.0.0', Request::fromGlobals()->ip());
    }

    public function testResolveClientIpTrustedProxy(): void
    {
        $_ENV['APP_TRUSTED_PROXIES'] = '10.0.0.1, bogus, , 10.0.0.2';
        putenv('APP_TRUSTED_PROXIES=10.0.0.1, bogus, , 10.0.0.2');

        self::setGlobals('GET', '/', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.2',
            'HTTP_X_FORWARDED_FOR' => 'bad-ip, 5.6.7.8, 9.9.9.9',
        ]);
        // Rightmost untrusted entry wins: the leftmost entries are
        // client-suppliable and must not become the client IP.
        $this->assertSame('9.9.9.9', Request::fromGlobals()->ip());

        self::setGlobals('GET', '/', [], [], [], [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_REAL_IP' => '  7.7.7.7 ',
        ]);
        $this->assertSame('7.7.7.7', Request::fromGlobals()->ip());

        self::setGlobals('GET', '/', [], [], [], ['REMOTE_ADDR' => '10.0.0.1']);
        $this->assertSame('10.0.0.1', Request::fromGlobals()->ip());
    }

    public function testParseHeaders(): void
    {
        $_SERVER = [
            'HTTP_X_CUSTOM' => 'v',
            'HTTP_ACCEPT' => 'application/json',
            'CONTENT_TYPE' => 'application/json',
            'CONTENT_LENGTH' => '12',
            'PHP_AUTH_USER' => 'alice',
            'PHP_AUTH_PW' => 'secret',
        ];
        $headers = Request::parseHeaders();
        $this->assertSame('v', $headers['x-custom']);
        $this->assertSame('application/json', $headers['accept']);
        $this->assertSame('application/json', $headers['content-type']);
        $this->assertSame('12', $headers['content-length']);
        $this->assertSame('Basic ' . base64_encode('alice:secret'), $headers['authorization']);
    }

    public function testParseHeadersWithoutAuthPassword(): void
    {
        $_SERVER = ['PHP_AUTH_USER' => 'bob'];
        $headers = Request::parseHeaders();
        $this->assertSame('Basic ' . base64_encode('bob:'), $headers['authorization']);
    }

    // ── misc accessors ──────────────────────────────────────────────

    public function testAccessors(): void
    {
        $req = new Request('post', '/Path', ['a' => '1'], ['X-Test' => 'Yes'], ['k' => 'v'], '9.9.9.9');
        $this->assertSame('POST', $req->method());
        $this->assertSame('/Path', $req->path());
        $this->assertSame(['a' => '1'], $req->query());
        $this->assertSame(['a' => '1'], $req->queryAll());
        $this->assertSame('1', $req->query('a'));
        $this->assertSame('d', $req->query('missing', 'd'));
        $this->assertSame(['x-test' => 'Yes'], $req->headers());
        $this->assertSame(['x-test' => 'Yes'], $req->headersAll());
        $this->assertSame('Yes', $req->header('X-TEST'));
        $this->assertNull($req->header('X-MISSING'));
        $this->assertSame('d', $req->header('X-MISSING', 'd'));
        $this->assertSame(['k' => 'v'], $req->body());
        $this->assertSame(['k' => 'v'], $req->jsonAll());
        $this->assertSame(['k' => 'v'], $req->inputAll());
        $this->assertSame('9.9.9.9', $req->ip());
        $this->assertSame('POST:/Path?a=1', $req->cacheKey());

        $req->setVersion(0);
        $this->assertSame(1, $req->version());
        $req->setVersion(3);
        $this->assertSame(3, $req->version());

        $handler = static fn () => 'h';
        $req->setVersionedHandler($handler);
        $this->assertSame($handler, $req->versionedHandler());

        $req->setUser(['id' => 1]);
        $this->assertSame(['id' => 1], $req->user());
        $req->setUser(null);
        $this->assertNull($req->user());

        $req->setAttribute('trace', 'abc');
        $this->assertSame('abc', $req->getAttribute('trace'));
        $this->assertNull($req->getAttribute('nope'));
    }

    public function testInputPrecedenceAndParams(): void
    {
        $req = new Request('GET', '/', ['k' => 'query', 'q' => '1'], [], ['k' => 'body']);
        $req->setParams(['k' => 'route', 'id' => "a\0b%00c"]);
        $this->assertSame('body', $req->input('k'));
        $this->assertSame('abc', $req->input('id'));
        $this->assertSame('abc', $req->param('id'));
        $this->assertSame('d', $req->param('missing', 'd'));

        $req2 = new Request('GET', '/', ['k' => 'query'], [], []);
        $req2->setParams(['k' => 'route']);
        $this->assertSame('route', $req2->input('k'));

        $req3 = new Request('GET', '/', ['k' => 'query'], [], []);
        $this->assertSame('query', $req3->input('k'));
        $this->assertSame('d', $req3->input('missing', 'd'));
    }

    public function testOnlyExceptAll(): void
    {
        $req = new Request('POST', '/', ['q' => '1'], [], ['a' => 1, 'b' => 2, 'c' => 3]);
        $this->assertSame(['a' => 1, 'c' => 3], $req->only(['a', 'c', 'zzz']));
        $this->assertSame(['a' => 1, 'c' => 3], $req->except(['b']));
        $this->assertSame(['q' => '1', 'a' => 1, 'b' => 2, 'c' => 3], $req->all());
    }

    public function testCacheKeyWithoutQuery(): void
    {
        $req = new Request('GET', '/x');
        $this->assertSame('GET:/x', $req->cacheKey());
    }
}
