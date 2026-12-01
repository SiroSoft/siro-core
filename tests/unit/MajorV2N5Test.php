<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Commands\LogReplayCommand;

/**
 * N5 regression: LogReplayExecutionTest used to define a global
 * App\Models\User fixture class (fillable ['username', 'pass', 'name']) at
 * file scope, which changed discoverAuthConfig() for every test running
 * later in the same process — PHPUnit loads test files alphabetically, so
 * LogReplayExecutionTest runs before this file, and the L15 CLI test had
 * to pin auth fields via .env to work around it.
 *
 * Discovery must return the default auth fields for a project that has no
 * User model of its own, no matter which User classes happen to be loaded
 * in the process. This test FAILS on base 06e115d0 (discovery returns
 * username/pass from the leaked fixture) and PASSES after the fix.
 */
final class MajorV2N5Test extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        parent::setUp();
        // A bare project dir: no routes, no migrations, no .env, no User model.
        $this->basePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_major_v2_n5_' . uniqid('', true);
        mkdir($this->basePath, 0777, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->basePath)) {
            @rmdir($this->basePath);
        }
        parent::tearDown();
    }

    public function testDiscoveryReturnsDefaultFieldsAfterLogReplayExecutionTest(): void
    {
        $cmd = new LogReplayCommand($this->basePath);
        $ref = new \ReflectionClass(LogReplayCommand::class);
        $m = $ref->getMethod('discoverAuthConfig');
        $m->setAccessible(true);
        /** @var array{endpoint:string,email_field:string,pass_field:string,token_path:string,refresh_endpoint:string} $cfg */
        $cfg = $m->invoke($cmd);
        // A User model loaded from another test/project must not leak in:
        // this project has no model, so the defaults apply.
        $this->assertSame('email', $cfg['email_field']);
        $this->assertSame('password', $cfg['pass_field']);
        $this->assertSame('/api/auth/login', $cfg['endpoint']);
        $this->assertSame('/api/auth/refresh', $cfg['refresh_endpoint']);
        $this->assertSame('data.token', $cfg['token_path']);

        // Same via authConfig() (no .env present, so it is pure discovery).
        $auth = $ref->getMethod('authConfig');
        $auth->setAccessible(true);
        /** @var array{endpoint:string,email_field:string,pass_field:string,token_path:string,refresh_endpoint:string} $cfg2 */
        $cfg2 = $auth->invoke($cmd);
        $this->assertSame('email', $cfg2['email_field']);
        $this->assertSame('password', $cfg2['pass_field']);
    }
}
