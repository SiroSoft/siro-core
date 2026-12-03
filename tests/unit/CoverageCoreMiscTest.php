<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\DB\DatabaseInterface;
use Siro\Core\DB\DatabaseInstance;
use Siro\Core\HttpResponse;
use Siro\Core\Mail;
use Siro\Core\Mercure;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\SendMailJob;
use Siro\Core\Testing\TestResponse;
use Siro\Core\URL;

/**
 * Lane B coverage: URL signing/validation, Mercure, SendMailJob,
 * Database facade branches, HttpResponse and Testing\TestResponse.
 */
final class CoverageCoreMiscTest extends TestCase
{
    /** @var array<string, string|null> */
    private array $savedEnv = [];
    private ?Container $savedContainer = null;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['APP_KEY', 'JWT_SECRET', 'APP_URL', 'MERCURE_HUB_URL', 'MERCURE_PUBLISHER_JWT'] as $key) {
            $value = $_ENV[$key] ?? null;
            $this->savedEnv[$key] = is_scalar($value) ? (string) $value : null;
        }
        Mail::fake();
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $value;
                putenv($key . '=' . $value);
            }
        }
        if ($this->savedContainer !== null) {
            Container::setInstance($this->savedContainer);
            $this->savedContainer = null;
        }
        Database::purgeAll();
        Database::setInstance(null);
        parent::tearDown();
    }

    private static function urlSecret(): string
    {
        $m = new \ReflectionMethod(URL::class, 'secret');
        $m->setAccessible(true);
        $secret = $m->invoke(null);
        \PHPUnit\Framework\Assert::assertIsString($secret);
        return $secret;
    }

    /** @return array{0: string, 1: string} [payload, signature] from a signed URL */
    private static function splitSigned(string $url): array
    {
        $query = parse_url($url, PHP_URL_QUERY);
        $query = is_string($query) ? $query : '';
        parse_str($query, $parts);
        $payload = $parts['payload'] ?? '';
        $signature = $parts['signature'] ?? '';
        return [
            is_string($payload) ? $payload : '',
            is_string($signature) ? $signature : '',
        ];
    }

    private static function configureSqlite(): void
    {
        Database::configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'charset' => 'utf8mb4',
            'slow_query_threshold' => 500,
        ]);
    }

    // ── URL ─────────────────────────────────────────────────────────

    public function testSignedRoundTrip(): void
    {
        // Hermetic: the full suite leaks APP_URL=http://localhost into
        // $_ENV (CommandSmokeTest boots temp apps from .env files and
        // Env::reset() does not remove keys Env::load() wrote). Pin the
        // default explicitly so this test does not depend on run order.
        $_ENV['APP_URL'] = 'http://localhost:8080';
        putenv('APP_URL=http://localhost:8080');
        $url = URL::signed('/invite', ['id' => 5]);
        $this->assertStringStartsWith('http://localhost:8080/invite?payload=', $url);
        [$payload, $signature] = self::splitSigned($url);
        $data = URL::validate($payload, $signature);
        $this->assertSame('/invite', $data['route'] ?? null);
        $this->assertSame(['id' => 5], $data['params'] ?? null);
        $this->assertArrayNotHasKey('expires', $data);
    }

    public function testSignedWithExpires(): void
    {
        $before = time();
        [$payload, $signature] = self::splitSigned(URL::signed('/x', [], 3600));
        $data = URL::validate($payload, $signature);
        $this->assertNotNull($data);
        $this->assertArrayHasKey('expires', $data);
        $expires = $data['expires'];
        $this->assertIsInt($expires);
        $this->assertGreaterThanOrEqual($before + 3590, $expires);
        $this->assertLessThanOrEqual($before + 3610, $expires);
    }

    public function testSignedCustomAndInvalidBaseUrl(): void
    {
        $_ENV['APP_URL'] = 'https://example.com/';
        putenv('APP_URL=https://example.com/');
        $this->assertStringStartsWith('https://example.com/invite?', URL::signed('invite'));

        $_ENV['APP_URL'] = 'not-a-url';
        putenv('APP_URL=not-a-url');
        $this->assertStringStartsWith('http://localhost:8080/invite?', URL::signed('/invite'));
    }

    public function testValidateBadSignature(): void
    {
        [$payload] = self::splitSigned(URL::signed('/x'));
        $this->assertNull(URL::validate($payload, 'bad-signature'));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid signature.');
        URL::validate($payload, 'bad-signature', true);
    }

    public function testValidateInvalidPayload(): void
    {
        $payload = rtrim(strtr(base64_encode('"just-a-string"'), '+/', '-_'), '=');
        $signature = hash_hmac('sha256', $payload, self::urlSecret());
        $this->assertNull(URL::validate($payload, $signature));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid payload.');
        URL::validate($payload, $signature, true);
    }

    public function testValidateExpired(): void
    {
        [$payload, $signature] = self::splitSigned(URL::signed('/x', [], -10));
        $this->assertNull(URL::validate($payload, $signature));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Signed URL has expired.');
        URL::validate($payload, $signature, true);
    }

    public function testValidateRequest(): void
    {
        [$payload, $signature] = self::splitSigned(URL::signed('/x', ['a' => 1]));
        $req = new Request('GET', '/x', ['payload' => $payload, 'signature' => $signature]);
        $data = URL::validateRequest($req);
        $this->assertSame('/x', $data['route'] ?? null);
        $this->assertSame(['a' => 1], $data['params'] ?? null);

        $missing = new Request('GET', '/x', []);
        $this->assertNull(URL::validateRequest($missing));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Missing signature parameters.');
        URL::validateRequest($missing, true);
    }

    public function testBase64UrlDecodeInvalidThrows(): void
    {
        $payload = '!!!not-base64!!!';
        $signature = hash_hmac('sha256', $payload, self::urlSecret());
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid base64 payload.');
        URL::validate($payload, $signature);
    }

    public function testSecretFallsBackToJwtSecret(): void
    {
        unset($_ENV['APP_KEY']);
        putenv('APP_KEY');
        $_ENV['JWT_SECRET'] = 'jwt-secret-covb';
        putenv('JWT_SECRET=jwt-secret-covb');
        [$payload, $signature] = self::splitSigned(URL::signed('/x'));
        $this->assertSame('/x', URL::validate($payload, $signature)['route'] ?? null);
    }

    public function testSecretThrowsWithoutAnyKey(): void
    {
        unset($_ENV['APP_KEY'], $_ENV['JWT_SECRET']);
        putenv('APP_KEY');
        putenv('JWT_SECRET');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_KEY or JWT_SECRET required for signed URLs.');
        URL::signed('/x');
    }

    // ── Mercure ─────────────────────────────────────────────────────

    public function testPublishWithoutJwtReturnsFalse(): void
    {
        $_ENV['MERCURE_PUBLISHER_JWT'] = '';
        putenv('MERCURE_PUBLISHER_JWT=');
        $this->assertFalse(Mercure::publish('posts', ['id' => 1]));
    }

    public function testPublishUnreachableHubReturnsFalse(): void
    {
        $_ENV['MERCURE_PUBLISHER_JWT'] = 'test-jwt';
        putenv('MERCURE_PUBLISHER_JWT=test-jwt');
        $_ENV['MERCURE_HUB_URL'] = 'http://127.0.0.1:9/.well-known/mercure';
        putenv('MERCURE_HUB_URL=http://127.0.0.1:9/.well-known/mercure');
        $this->assertFalse(Mercure::publish('posts', ['id' => 1], 'update'));
    }

    public function testTopic(): void
    {
        $this->assertSame('/api/posts', Mercure::topic('posts'));
        $this->assertSame('/api/posts/7', Mercure::topic('posts', 7));
        $this->assertSame('/api/posts/abc', Mercure::topic('posts', 'abc'));
    }

    // ── SendMailJob ─────────────────────────────────────────────────

    public function testHandleHtmlMail(): void
    {
        $job = new SendMailJob();
        $job->handle([
            'to' => 'a@example.com',
            'subject' => 'Hi',
            'body' => '<b>hello</b>',
            'content_type' => 'text/html',
            'reply_to' => 'r@example.com',
            'cc' => ['c@example.com', ['nested']],
            'bcc' => ['b@example.com', ['nested']],
            'attachments' => [
                ['path' => (string) getcwd() . '/composer.json', 'name' => 'composer.json'],
                'not-an-array',
                ['no-path' => 1],
            ],
        ]);
        /** @var array<int, array<string, mixed>> $mails */
        $mails = Mail::getFakedMails();
        $this->assertCount(1, $mails);
        $this->assertSame('a@example.com', $mails[0]['to']);
        $this->assertSame('Hi', $mails[0]['subject']);
        $this->assertSame('<b>hello</b>', $mails[0]['body']);
        $this->assertSame('text/html', $mails[0]['content_type']);
        $this->assertSame('r@example.com', $mails[0]['reply_to']);
        $this->assertSame(['c@example.com'], $mails[0]['cc']);
        $this->assertSame(['b@example.com'], $mails[0]['bcc']);
        $attachments = $mails[0]['attachments'];
        $this->assertIsArray($attachments);
        $this->assertCount(1, $attachments);
        $this->assertIsArray($attachments[0]);
        $this->assertSame('composer.json', $attachments[0]['name']);
    }

    public function testHandleTextMailDefaults(): void
    {
        $job = new SendMailJob();
        $job->handle(['to' => 't@example.com', 'subject' => 'Plain', 'body' => 'plain text']);
        /** @var array<int, array<string, mixed>> $mails */
        $mails = Mail::getFakedMails();
        $this->assertCount(1, $mails);
        $this->assertSame('text/plain', $mails[0]['content_type']);
        $this->assertSame([], $mails[0]['cc']);
        $this->assertSame([], $mails[0]['bcc']);
        $this->assertSame([], $mails[0]['attachments']);
    }

    public function testHandleScalarPathAttachmentThrows(): void
    {
        $job = new SendMailJob();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Attachment file not found: 123');
        $job->handle([
            'to' => 'a@example.com',
            'subject' => 'S',
            'body' => 'b',
            'attachments' => [['path' => 123]],
        ]);
    }

    public function testHandleNonScalarFieldsAreIgnored(): void
    {
        $job = new SendMailJob();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Recipient and body are required.');
        $job->handle(['to' => ['array'], 'subject' => ['array'], 'body' => ['array']]);
    }

    // ── Database facade ─────────────────────────────────────────────

    public function testGetInstanceFromContainerBinding(): void
    {
        $this->savedContainer = Container::getInstance();
        $custom = new DatabaseInstance();
        $custom->configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'charset' => 'utf8mb4',
            'slow_query_threshold' => 500,
        ]);
        $container = new Container();
        $container->instance(DatabaseInterface::class, $custom);
        Container::setInstance($container);
        Database::setInstance(null);
        $this->assertSame($custom, Database::getInstance());
    }

    public function testCacheReturnsDatabaseInterface(): void
    {
        self::configureSqlite();
        $this->assertInstanceOf(DatabaseInterface::class, Database::cache(60));
    }

    public function testExecStatementAndSelect(): void
    {
        self::configureSqlite();
        Database::execStatement('CREATE TABLE covb_misc (id INTEGER PRIMARY KEY, v TEXT)');
        $this->assertSame(1, Database::execute("INSERT INTO covb_misc (v) VALUES ('x')"));
        $rows = Database::select('SELECT v FROM covb_misc');
        $this->assertSame([['v' => 'x']], $rows);
    }

    public function testSelectCached(): void
    {
        self::configureSqlite();
        Database::execStatement('CREATE TABLE covb_misc2 (id INTEGER PRIMARY KEY, v TEXT)');
        Database::execute("INSERT INTO covb_misc2 (v) VALUES ('cached')");
        $sql = 'SELECT v FROM covb_misc2';
        $first = Database::selectCached($sql, [], 60);
        $this->assertSame([['v' => 'cached']], $first);
        // Second call hits the cache and returns the same rows.
        $this->assertSame($first, Database::selectCached($sql, [], 60));
        // ttl 0 bypasses the cache entirely.
        $this->assertSame([['v' => 'cached']], Database::selectCached($sql, [], 0));
    }

    public function testNestedTransactions(): void
    {
        self::configureSqlite();
        Database::execStatement('CREATE TABLE covb_misc3 (id INTEGER PRIMARY KEY, v TEXT)');
        $this->assertSame(0, Database::txDepth());

        Database::beginNested();
        $this->assertSame(1, Database::txDepth());
        Database::beginNested();
        $this->assertSame(2, Database::txDepth());
        Database::execute("INSERT INTO covb_misc3 (v) VALUES ('inner')");
        Database::rollBackNested();
        $this->assertSame(1, Database::txDepth());
        $this->assertSame([], Database::select('SELECT v FROM covb_misc3'));

        Database::execute("INSERT INTO covb_misc3 (v) VALUES ('outer')");
        Database::commitNested();
        $this->assertSame(0, Database::txDepth());
        $this->assertSame([['v' => 'outer']], Database::select('SELECT v FROM covb_misc3'));

        // No-ops at depth 0.
        Database::commitNested();
        Database::rollBackNested();
        $this->assertSame(0, Database::txDepth());
    }

    // ── HttpResponse ────────────────────────────────────────────────

    public function testJsonInvalidReturnsEmptyAndCaches(): void
    {
        $resp = new HttpResponse(200, 'not json', '');
        $first = $resp->json();
        $this->assertSame([], $first);
        $this->assertSame($first, $resp->json());
    }

    public function testJsonValid(): void
    {
        $resp = new HttpResponse(201, '{"a":1}', '');
        $this->assertSame(['a' => 1], $resp->json());
        $this->assertSame(201, $resp->status());
        $this->assertSame('{"a":1}', $resp->body());
    }

    public function testOkAndFailedBoundaries(): void
    {
        $this->assertFalse((new HttpResponse(199, '', ''))->ok());
        $this->assertFalse((new HttpResponse(199, '', ''))->failed());
        $this->assertTrue((new HttpResponse(200, '', ''))->ok());
        $this->assertTrue((new HttpResponse(299, '', ''))->ok());
        $this->assertFalse((new HttpResponse(300, '', ''))->ok());
        $this->assertFalse((new HttpResponse(399, '', ''))->failed());
        $this->assertTrue((new HttpResponse(400, '', ''))->failed());
        $this->assertTrue((new HttpResponse(500, '', ''))->failed());
    }

    public function testHeaderLookup(): void
    {
        $raw = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nX-Custom: Yes";
        $resp = new HttpResponse(200, '', $raw);
        $this->assertSame('application/json', $resp->header('Content-Type'));
        $this->assertSame('application/json', $resp->header('content-type'));
        $this->assertSame('Yes', $resp->header('X-CUSTOM'));
        $this->assertSame('', $resp->header('X-Missing'));
    }

    public function testHeadersParsingSkipsStatusLine(): void
    {
        $raw = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nX-Custom: Yes";
        $this->assertSame(
            ['content-type' => 'application/json', 'x-custom' => 'Yes'],
            (new HttpResponse(200, '', $raw))->headers()
        );
        $this->assertSame([], (new HttpResponse(200, '', ''))->headers());
    }

    // ── Testing\TestResponse ────────────────────────────────────────

    private static function makeTestResponse(): TestResponse
    {
        return new TestResponse(new Response([
            'success' => true,
            'message' => 'ok',
            'data' => ['id' => 5, 'tags' => ['a', 'b']],
            'meta' => [],
        ], 200));
    }

    public function testStatusCodeAndJson(): void
    {
        $tr = self::makeTestResponse();
        $this->assertSame(200, $tr->statusCode());
        $json = $tr->json();
        $this->assertIsArray($json['data']);
        $this->assertSame(5, $json['data']['id']);
    }

    public function testAssertChainReturnsSelf(): void
    {
        $tr = self::makeTestResponse();
        $tr->assertOk()
            ->assertSuccessful()
            ->assertJsonPath('data.id', 5)
            ->assertJsonPathExists('data.tags')
            ->assertJsonFragment(['id' => 5])
            ->assertJsonCount(2, 'data.tags');
        $this->assertSame(200, $tr->statusCode());
    }

    public function testAssertStatusVariants(): void
    {
        $this->assertSame(201, (new TestResponse(new Response([], 201)))->assertCreated()->statusCode());
        $this->assertSame(204, (new TestResponse(new Response([], 204)))->assertNoContent()->statusCode());
        $this->assertSame(403, (new TestResponse(new Response([], 403)))->assertForbidden()->statusCode());
        $this->assertSame(404, (new TestResponse(new Response([], 404)))->assertNotFound()->statusCode());
        $this->assertSame(422, (new TestResponse(new Response([], 422)))->assertUnprocessable()->statusCode());
    }

    public function testAssertSuccessfulFailsWhenNotSuccessful(): void
    {
        $tr = new TestResponse(new Response(['success' => false], 200));
        $this->expectException(AssertionFailedError::class);
        $tr->assertSuccessful();
    }

    public function testAssertJsonPathMissingFails(): void
    {
        $tr = self::makeTestResponse();
        $this->expectException(AssertionFailedError::class);
        $tr->assertJsonPath('data.missing', 1);
    }

    public function testAssertJsonPathExistsMissingFails(): void
    {
        $tr = self::makeTestResponse();
        $this->expectException(AssertionFailedError::class);
        $tr->assertJsonPathExists('nope');
    }

    public function testAssertJsonCountOnNonArrayFails(): void
    {
        $tr = self::makeTestResponse();
        $this->expectException(AssertionFailedError::class);
        $tr->assertJsonCount(1, 'data.id');
    }
}
