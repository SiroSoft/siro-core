<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Auth\ApiKey;
use Siro\Core\Database;
use Siro\Core\Env;

/**
 * Auth\ApiKey: create/validate/revoke/scopes against SQLite.
 */
final class ApiKeyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Env::reset();
        Database::purgeAll();
        Database::configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'slow_query_threshold' => 500,
        ]);
        ApiKey::createTable();
    }

    protected function tearDown(): void
    {
        Database::purgeAll();
        parent::tearDown();
    }

    public function testCreateReturnsToken(): void
    {
        $result = ApiKey::create('TestKey', 'read', 1);
        $this->assertNotEmpty($result['token']);
        $this->assertSame('TestKey', $result['name']);
        $this->assertSame('read', $result['scopes']);
    }

    public function testValidateValidToken(): void
    {
        $result = ApiKey::create('Key1', 'read,write', 1);
        $key = ApiKey::validate($result['token']);
        $this->assertNotNull($key);
        $this->assertSame('Key1', $key['name']);
    }

    public function testValidateInvalidToken(): void
    {
        $this->assertNull(ApiKey::validate('invalid-token'));
    }

    public function testHasScope(): void
    {
        $result = ApiKey::create('Key2', 'read,write', 1);
        $this->assertTrue(ApiKey::hasScope($result['token'], 'write'));
        $this->assertTrue(ApiKey::hasScope($result['token'], 'read'));
        $this->assertFalse(ApiKey::hasScope($result['token'], 'admin'));
    }

    public function testRevoke(): void
    {
        $result = ApiKey::create('Key3', 'read', 1);
        $this->assertNotNull(ApiKey::validate($result['token']));
        ApiKey::revoke($result['token']);
        $this->assertNull(ApiKey::validate($result['token']));
    }

    public function testRevokeAllForUser(): void
    {
        ApiKey::create('K1', 'read', 1);
        ApiKey::create('K2', 'read', 1);
        ApiKey::create('K3', 'read', 2);
        ApiKey::revokeAllForUser(1);
        $keys = ApiKey::listForUser(1);
        $this->assertCount(0, $keys);
        $keys2 = ApiKey::listForUser(2);
        $this->assertCount(1, $keys2);
    }

    public function testListForUser(): void
    {
        ApiKey::create('A', 'read', 1);
        ApiKey::create('B', 'read', 1);
        $keys = ApiKey::listForUser(1);
        $this->assertCount(2, $keys);
    }

    public function testCreateWithPlanPersists(): void
    {
        $result = ApiKey::create('Partner', 'read,write', 1, 0, 'partner');
        $this->assertSame('partner', $result['plan']);

        $key = ApiKey::validate($result['token']);
        $this->assertNotNull($key);
        $this->assertSame('partner', $key['plan']);
    }

    public function testCreateDefaultsToFreePlan(): void
    {
        $result = ApiKey::create('Plain', 'read', 1);
        $this->assertSame('free', $result['plan']);

        $key = ApiKey::validate($result['token']);
        $this->assertNotNull($key);
        $this->assertSame('free', $key['plan']);
    }

    public function testPlanIsNormalized(): void
    {
        $result = ApiKey::create('Messy', 'read', 1, 0, '  Partner ');
        $this->assertSame('partner', $result['plan']);

        $empty = ApiKey::create('Empty', 'read', 1, 0, '   ');
        $this->assertSame('free', $empty['plan']);
    }

    public function testSetPlan(): void
    {
        $result = ApiKey::create('Flip', 'read', 1);
        $before = ApiKey::validate($result['token']);
        $this->assertNotNull($before);
        $this->assertSame('free', $before['plan']);

        $this->assertTrue(ApiKey::setPlan($result['token'], 'partner'));
        $after = ApiKey::validate($result['token']);
        $this->assertNotNull($after);
        $this->assertSame('partner', $after['plan']);

        $this->assertFalse(ApiKey::setPlan('no-such-token', 'partner'));
    }

    public function testListForUserIncludesPlan(): void
    {
        ApiKey::create('A', 'read', 1, 0, 'partner');
        ApiKey::create('B', 'read', 1);
        $keys = ApiKey::listForUser(1);
        $this->assertCount(2, $keys);
        $plans = array_column($keys, 'plan');
        $this->assertContains('partner', $plans);
        $this->assertContains('free', $plans);
    }

    public function testCreateTableAddsPlanColumnToLegacyTable(): void
    {
        // Simulate a table created before the plan column existed.
        Database::execute('DROP TABLE IF EXISTS api_keys');
        Database::execute(
            'CREATE TABLE api_keys ('
            . 'id INTEGER PRIMARY KEY AUTOINCREMENT, '
            . 'name VARCHAR(255) NOT NULL, '
            . 'token_hash VARCHAR(64) UNIQUE NOT NULL, '
            . 'token_bcrypt VARCHAR(255) DEFAULT NULL, '
            . 'scopes VARCHAR(100) NOT NULL DEFAULT \'read\', '
            . 'user_id INTEGER DEFAULT 0, '
            . 'created_at INTEGER NOT NULL, '
            . 'expires_at INTEGER DEFAULT 0, '
            . 'last_used_at INTEGER)'
        );

        ApiKey::createTable();

        $columns = Database::select('PRAGMA table_info(api_keys)');
        $names = array_column($columns, 'name');
        $this->assertContains('plan', $names);

        // Keys created before the upgrade validate with the default plan.
        $legacy = ApiKey::create('Legacy', 'read', 1);
        $this->assertSame('free', $legacy['plan']);
        $legacyKey = ApiKey::validate($legacy['token']);
        $this->assertNotNull($legacyKey);
        $this->assertSame('free', $legacyKey['plan']);

        // And a plan can now be stored on the upgraded table.
        $partner = ApiKey::create('Upgraded', 'read', 1, 0, 'partner');
        $partnerKey = ApiKey::validate($partner['token']);
        $this->assertNotNull($partnerKey);
        $this->assertSame('partner', $partnerKey['plan']);
    }
}
