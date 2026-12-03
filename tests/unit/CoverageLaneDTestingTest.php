<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use RuntimeException;
use Siro\Core\Database;
use Siro\Core\Env;
use Siro\Core\Event;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\Router;
use Siro\Core\Testing\Faker;
use Siro\Core\Testing\TestClient;

/**
 * Coverage for Testing/ (excluding TestResponse, owned by Lane B):
 * Factory multi-make + persist failure, Faker coercion/swap branches,
 * TestClient withHeaders/withToken/putJson/patchJson + the masked-warning
 * branch inside call().
 */
final class CoverageLaneDTestingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Env::reset();
        Database::purgeAll();
        Database::configure(['driver' => 'sqlite', 'database' => ':memory:']);
        Database::execute(
            'CREATE TABLE cov_lane_d_things (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT,'
            . ' note TEXT, created_at TEXT, updated_at TEXT)'
        );
    }

    protected function tearDown(): void
    {
        Event::flush();
        Database::purgeAll();
        parent::tearDown();
    }

    public function testFactoryMakeWithCountReturnsList(): void
    {
        $rows = CovLaneDThingFactory::new()->count(3)->make();
        $this->assertIsArray($rows);
        $this->assertCount(3, $rows);
        foreach ($rows as $row) {
            $this->assertIsArray($row);
            $this->assertArrayHasKey('name', $row);
            $this->assertNotSame('', $row['name']);
        }
        $single = CovLaneDThingFactory::new()->make();
        $this->assertIsArray($single);
        $this->assertArrayHasKey('name', $single);
    }

    public function testFactoryCreateFailsWhenModelSaveReturnsFalse(): void
    {
        // Model::save() returns false when a `saving` listener vetoes the
        // write; the factory must surface that as a RuntimeException.
        Event::on('cov_lane_d_things.saving', static fn (): bool => false);
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Factory failed to persist');
            CovLaneDThingFactory::new()->create();
        } finally {
            Event::off('cov_lane_d_things.saving');
        }
    }

    public function testFakerSentenceShape(): void
    {
        $sentence = Faker::sentence(3);
        $this->assertMatchesRegularExpression('/^[A-Z].*\.$/', $sentence);
        $this->assertCount(3, explode(' ', $sentence));
        // Zero words still yields a one-word sentence.
        $one = Faker::sentence(0);
        $this->assertCount(1, explode(' ', $one));
        $this->assertStringEndsWith('.', $one);
    }

    public function testFakerTextCoercions(): void
    {
        $method = new ReflectionMethod(Faker::class, 'text');
        $method->setAccessible(true);
        $this->assertSame('hello', $method->invoke(null, 'hello'));
        $this->assertSame('42', $method->invoke(null, 42));
        $this->assertSame('1.5', $method->invoke(null, 1.5));
        $this->assertSame('1', $method->invoke(null, true));
        $this->assertSame('', $method->invoke(null, []));
        $this->assertSame('', $method->invoke(null, null));
    }

    public function testFakerDateSwapsInvertedRange(): void
    {
        $value = Faker::date('now', '-2 years');
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value);
        $ts = strtotime($value);
        $this->assertGreaterThan(time() - 2 * 366 * 24 * 3600, $ts);
        $this->assertLessThanOrEqual(time(), $ts);
    }

    public function testFakerBooleanChanceBounds(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->assertFalse(Faker::boolean(0));
            $this->assertTrue(Faker::boolean(100));
            $this->assertFalse(Faker::boolean(-5));
            $this->assertTrue(Faker::boolean(150));
        }
    }

    public function testFakerIntBetweenSwapsInvertedBounds(): void
    {
        for ($i = 0; $i < 20; $i++) {
            $value = Faker::intBetween(10, 1);
            $this->assertGreaterThanOrEqual(1, $value);
            $this->assertLessThanOrEqual(10, $value);
        }
    }

    public function testWithHeadersAndWithTokenReachTheRoute(): void
    {
        $router = new Router();
        $router->get('/api/echo', static fn (Request $request): Response => Response::success([
            'auth' => $request->header('authorization', ''),
            'custom' => $request->header('x-custom', ''),
        ]));

        $client = TestClient::through($router)
            ->withHeaders(['X-Custom' => 'abc'])
            ->withToken('tok123');
        $client->get('/api/echo')
            ->assertOk()
            ->assertJsonPath('data.auth', 'Bearer tok123')
            ->assertJsonPath('data.custom', 'abc');

        // withHeaders clones: the base client still sends no headers.
        TestClient::through($router)->get('/api/echo')
            ->assertOk()
            ->assertJsonPath('data.auth', '')
            ->assertJsonPath('data.custom', '');
    }

    public function testPutAndPatchJson(): void
    {
        $router = new Router();
        $router->put('/api/item', static fn (Request $request): Response => Response::success([
            'method' => 'PUT',
            'name' => $request->input('name', ''),
        ]));
        $router->patch('/api/item', static fn (Request $request): Response => Response::success([
            'method' => 'PATCH',
            'name' => $request->input('name', ''),
        ]));

        $client = TestClient::through($router);
        $client->putJson('/api/item', ['name' => 'P'])
            ->assertOk()
            ->assertJsonPath('data.method', 'PUT')
            ->assertJsonPath('data.name', 'P');
        $client->patchJson('/api/item', ['name' => 'Q'])
            ->assertOk()
            ->assertJsonPath('data.method', 'PATCH')
            ->assertJsonPath('data.name', 'Q');
    }

    public function testMaskedWarningInsideDispatchIsNotConvertedTo500(): void
    {
        // call() installs a handler that throws on warnings — unless the
        // severity is masked by error_reporting() at the trigger site, in
        // which case it returns false and the handler runs normally.
        $router = new Router();
        $router->get('/api/masked', static function (): Response {
            error_reporting(E_ALL & ~E_USER_WARNING);
            trigger_error('masked warning', E_USER_WARNING);
            return Response::success(['ok' => true]);
        });
        TestClient::through($router)->get('/api/masked')
            ->assertOk()
            ->assertJsonPath('data.ok', true);
    }
}
