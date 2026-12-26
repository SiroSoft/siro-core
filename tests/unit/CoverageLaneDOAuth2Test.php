<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use DateTimeImmutable;
use Defuse\Crypto\Crypto;
use Defuse\Crypto\Key;
use Laminas\Diactoros\Response as DiactorosResponse;
use Laminas\Diactoros\Stream;
use League\OAuth2\Server\AuthorizationServer as LeagueAuthorizationServer;
use League\OAuth2\Server\ResourceServer as LeagueResourceServer;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Siro\Core\Auth\JWT;
use Siro\Core\Auth\OAuth2\AccessTokenRepository;
use Siro\Core\Auth\OAuth2\AuthCodeRepository;
use Siro\Core\Auth\OAuth2\AuthorizationServer;
use Siro\Core\Auth\OAuth2\ClientRepository;
use Siro\Core\Auth\OAuth2\Entities\ClientEntity;
use Siro\Core\Auth\OAuth2\Entities\ScopeEntity;
use Siro\Core\Auth\OAuth2\OAuthClient;
use Siro\Core\Auth\OAuth2\RefreshTokenRepository;
use Siro\Core\Config;
use Siro\Core\Database;
use Siro\Core\Env;
use Siro\Core\Request;
use Siro\Core\Tests\OAuth2TestTrait;

/**
 * Coverage for Auth/OAuth2 (excluding ScopeRepository, owned by Lane C):
 * token/code/client repositories, the client registry, and the
 * AuthorizationServer config / create / revoke / validate paths.
 */
final class CoverageLaneDOAuth2Test extends TestCase
{
    use OAuth2TestTrait;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::setUpOAuth2Class();
    }

    public static function tearDownAfterClass(): void
    {
        self::tearDownOAuth2Class();
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOAuth2();
    }

    protected function tearDown(): void
    {
        Database::purgeAll();
        parent::tearDown();
    }

    private function clientEntity(): ClientEntity
    {
        $entity = new ClientEntity();
        $entity->setIdentifier($this->oauthClient['client_id']);
        $entity->setName('Test Partner');
        return $entity;
    }

    public function testUnknownTokensAreRevoked(): void
    {
        $this->assertTrue((new AccessTokenRepository())->isAccessTokenRevoked('no-such-token'));
        $this->assertTrue((new AuthCodeRepository())->isAuthCodeRevoked('no-such-code'));
        $this->assertTrue((new RefreshTokenRepository())->isRefreshTokenRevoked('no-such-refresh'));
    }

    public function testAccessTokenPersistAndRevokeRoundTrip(): void
    {
        $repo = new AccessTokenRepository();
        $scope = new ScopeEntity();
        $scope->setIdentifier('read');
        $token = $repo->getNewToken($this->clientEntity(), [$scope], 'user-1');
        $token->setIdentifier('cov-at-1');
        $token->setExpiryDateTime(new DateTimeImmutable('+1 hour'));
        $repo->persistNewAccessToken($token);
        $this->assertFalse($repo->isAccessTokenRevoked('cov-at-1'));
        $repo->revokeAccessToken('cov-at-1');
        $this->assertTrue($repo->isAccessTokenRevoked('cov-at-1'));
    }

    public function testAuthCodePersistAndRevokeRoundTrip(): void
    {
        $repo = new AuthCodeRepository();
        $code = $repo->getNewAuthCode();
        $code->setIdentifier('cov-ac-1');
        $code->setClient($this->clientEntity());
        $code->setUserIdentifier('user-1');
        $code->setRedirectUri('http://127.0.0.1:18999/callback');
        $code->setExpiryDateTime(new DateTimeImmutable('+10 minutes'));
        $repo->persistNewAuthCode($code);
        $this->assertFalse($repo->isAuthCodeRevoked('cov-ac-1'));
        $repo->revokeAuthCode('cov-ac-1');
        $this->assertTrue($repo->isAuthCodeRevoked('cov-ac-1'));
    }

    public function testRefreshTokenPersistAndRevokeRoundTrip(): void
    {
        $tokenRepo = new AccessTokenRepository();
        $token = $tokenRepo->getNewToken($this->clientEntity(), [], null);
        $token->setIdentifier('cov-at-2');
        $token->setExpiryDateTime(new DateTimeImmutable('+1 hour'));
        $tokenRepo->persistNewAccessToken($token);

        $repo = new RefreshTokenRepository();
        $refresh = $repo->getNewRefreshToken();
        $refresh->setIdentifier('cov-rt-1');
        $refresh->setAccessToken($token);
        $refresh->setExpiryDateTime(new DateTimeImmutable('+1 day'));
        $repo->persistNewRefreshToken($refresh);
        $this->assertFalse($repo->isRefreshTokenRevoked('cov-rt-1'));
        $repo->revokeRefreshToken('cov-rt-1');
        $this->assertTrue($repo->isRefreshTokenRevoked('cov-rt-1'));
    }

    public function testClientRepositoryRevokedAndEmptyIdReturnNull(): void
    {
        $repo = new ClientRepository();
        $client = OAuthClient::create([
            'name' => 'Doomed',
            'redirect_uris' => ['http://127.0.0.1:18999/callback'],
            'grants' => ['client_credentials'],
            'scopes' => ['read'],
        ]);
        $this->assertNotNull($repo->getClientEntity($client['client_id']));
        $this->assertTrue($repo->validateClient($client['client_id'], $client['client_secret'], 'client_credentials'));
        $this->assertTrue(OAuthClient::revoke($client['client_id']));
        $this->assertNull($repo->getClientEntity($client['client_id']));
        $this->assertFalse($repo->validateClient($client['client_id'], $client['client_secret'], null));

        // A row whose client_id is empty can never resolve to an entity.
        Database::execute(
            'INSERT INTO oauth_clients (client_id, name, secret_hash, redirect_uris, grants, scopes,'
            . ' is_confidential, revoked, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
            ['', 'Empty', '', '[]', '[]', '', 1, 0, time()]
        );
        $this->assertNull($repo->getClientEntity(''));
    }

    public function testClientRepositoryValidateClientBranches(): void
    {
        $repo = new ClientRepository();
        // Public client: no secret needed, any grant check is skipped.
        $this->assertTrue($repo->validateClient($this->oauthPublicClient['client_id'], null, null));
        $this->assertTrue(
            $repo->validateClient($this->oauthPublicClient['client_id'], null, 'authorization_code')
        );
        // Confidential client asking for a grant it does not hold.
        $this->assertFalse(
            $repo->validateClient($this->oauthClient['client_id'], $this->oauthClient['client_secret'], 'password')
        );
        // Confidential client without a secret.
        $this->assertFalse($repo->validateClient($this->oauthClient['client_id'], null, 'client_credentials'));
        $this->assertFalse($repo->validateClient($this->oauthClient['client_id'], '', 'client_credentials'));
    }

    public function testHandleRevokeRequestSwallowsNonCryptoErrors(): void
    {
        // A well-formed refresh token whose revocation hits a database
        // error must still return 200 (the generic \Throwable catch).
        $key = Key::loadFromAsciiSafeString(self::$oauthEncryptionKey);
        $encrypted = Crypto::encrypt(
            (string) json_encode([
                'client_id' => $this->oauthClient['client_id'],
                'refresh_token_id' => 'cov-rt-generic',
            ]),
            $key
        );
        Database::execute('DROP TABLE oauth_refresh_tokens');
        try {
            $request = new Request(
                'POST',
                '/oauth/revoke',
                [],
                ['Content-Type' => 'application/x-www-form-urlencoded'],
                [
                    'client_id' => $this->oauthClient['client_id'],
                    'client_secret' => $this->oauthClient['client_secret'],
                    'token' => $encrypted,
                    'token_type_hint' => 'refresh_token',
                ]
            );
            $response = AuthorizationServer::handleRevokeRequest($request);
            $this->assertSame(200, $response->statusCode());
        } finally {
            AuthorizationServer::createTables();
        }
    }

    public function testHandleRevokeRequestWithPlainStringKeyIgnoresGarbageRefreshToken(): void
    {
        // With a plain-string (non-Defuse) encryption key, revoke decrypts
        // with a password (533) and a garbage token raises
        // WrongKeyOrModifiedCiphertextException (547) — swallowed, still 200.
        $saved = $_ENV['OAUTH_ENCRYPTION_KEY'] ?? null;
        $_ENV['OAUTH_ENCRYPTION_KEY'] = 'plain-string-key-for-revoke-test';
        putenv('OAUTH_ENCRYPTION_KEY=plain-string-key-for-revoke-test');
        Env::reset();
        AuthorizationServer::resetConfigCache();
        try {
            $request = new Request(
                'POST',
                '/oauth/revoke',
                [],
                ['Content-Type' => 'application/x-www-form-urlencoded'],
                [
                    'client_id' => $this->oauthClient['client_id'],
                    'client_secret' => $this->oauthClient['client_secret'],
                    'token' => 'garbage-token',
                    'token_type_hint' => 'refresh_token',
                ]
            );
            $response = AuthorizationServer::handleRevokeRequest($request);
            $this->assertSame(200, $response->statusCode());
        } finally {
            if ($saved !== null) {
                $_ENV['OAUTH_ENCRYPTION_KEY'] = $saved;
                putenv('OAUTH_ENCRYPTION_KEY=' . $saved);
            } else {
                unset($_ENV['OAUTH_ENCRYPTION_KEY']);
                putenv('OAUTH_ENCRYPTION_KEY');
            }
            Env::reset();
            AuthorizationServer::resetConfigCache();
        }
    }

    public function testHandleRevokeRequestWithEmptyEncryptionKeyIgnoresGarbageRefreshToken(): void
    {
        // encryptionKey('') returns '' (line 213); revoke then decrypts
        // with a password (533) and the garbage token raises WrongKey (547),
        // which is swallowed per RFC 7009 — still 200.
        $saved = $_ENV['OAUTH_ENCRYPTION_KEY'] ?? null;
        unset($_ENV['OAUTH_ENCRYPTION_KEY']);
        putenv('OAUTH_ENCRYPTION_KEY');
        Env::reset();
        AuthorizationServer::resetConfigCache();
        try {
            $request = new Request(
                'POST',
                '/oauth/revoke',
                [],
                ['Content-Type' => 'application/x-www-form-urlencoded'],
                [
                    'client_id' => $this->oauthClient['client_id'],
                    'client_secret' => $this->oauthClient['client_secret'],
                    'token' => 'garbage-token',
                    'token_type_hint' => 'refresh_token',
                ]
            );
            $response = AuthorizationServer::handleRevokeRequest($request);
            $this->assertSame(200, $response->statusCode());
        } finally {
            if ($saved !== null) {
                $_ENV['OAUTH_ENCRYPTION_KEY'] = $saved;
                putenv('OAUTH_ENCRYPTION_KEY=' . $saved);
            }
            Env::reset();
            AuthorizationServer::resetConfigCache();
        }
    }

    public function testClientEntityAllowedGrantsRoundTrip(): void
    {
        $entity = new ClientEntity();
        $entity->setAllowedGrants(['authorization_code', 'refresh_token']);
        $this->assertSame(['authorization_code', 'refresh_token'], $entity->getAllowedGrants());
        $entity->setAllowedScopes(['read', 'write']);
        $this->assertSame(['read', 'write'], $entity->getAllowedScopes());
    }

    public function testOAuthClientCreateRejectsEmptyGrants(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('at least one grant type');
        OAuthClient::create(['name' => 'NoGrants', 'grants' => []]);
    }

    public function testOAuthClientCreateRejectsEmptyName(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('name is required');
        OAuthClient::create(['name' => '  ']);
    }

    public function testOAuthClientValidateSecretForPublicClientIsFalse(): void
    {
        // Public clients store no secret hash: any secret is invalid.
        $this->assertFalse(OAuthClient::validateSecret($this->oauthPublicClient['client_id'], 'whatever'));
        $this->assertFalse(OAuthClient::validateSecret('no-such-client', 'whatever'));
        $this->assertTrue(
            OAuthClient::validateSecret($this->oauthClient['client_id'], $this->oauthClient['client_secret'])
        );
        $this->assertFalse(
            OAuthClient::validateSecret($this->oauthClient['client_id'], 'wrong-secret')
        );
    }

    public function testOAuthClientScopesParsing(): void
    {
        $this->assertSame([], OAuthClient::scopes(['scopes' => '']));
        $this->assertSame([], OAuthClient::scopes([]));
        $this->assertSame(['read', 'write'], OAuthClient::scopes(['scopes' => 'Read, WRITE ']));
        $this->assertSame(['a', 'b'], OAuthClient::redirectUris(['redirect_uris' => '["a", "b"]']));
        $this->assertSame([], OAuthClient::redirectUris(['redirect_uris' => 'not-json']));
        $this->assertSame([], OAuthClient::grants(['grants' => 'not-json']));
    }

    public function testCreateTablesOnMysql(): void
    {
        // Local MySQL root is auth_socket-only, so TCP root logins fail here.
        // The test creates its own throwaway TCP user + database through the
        // unix socket and drops both afterwards; nothing persists.
        try {
            $admin = new \PDO('mysql:unix_socket=/var/run/mysqld/mysqld.sock', 'root', '');
        } catch (\PDOException) {
            try {
                // CI MySQL service container: TCP root with empty password,
                // no unix socket on the runner.
                $admin = new \PDO('mysql:host=127.0.0.1;port=3306', 'root', '');
            } catch (\PDOException) {
                $this->markTestSkipped('MySQL not available (no socket, no 127.0.0.1:3306)');
            }
        }
        $admin->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $admin->exec('DROP DATABASE IF EXISTS siro_cov_lane_d_oauth');
        $admin->exec('DROP USER IF EXISTS \'cov_lane_d\'@\'%\'');
        $admin->exec('CREATE DATABASE siro_cov_lane_d_oauth');
        $admin->exec(
            // Host '%' not '127.0.0.1': CI service containers NAT the
            // runner as 172.x, so a 127.0.0.1 account is denied.
            // Default auth plugin (caching_sha2_password): MySQL 8.4
            // disables mysql_native_password, naming it errors 1524.
            'CREATE USER \'cov_lane_d\'@\'%\' IDENTIFIED BY \'cov-lane-d-test\''
        );
        $admin->exec('GRANT ALL PRIVILEGES ON siro_cov_lane_d_oauth.* TO \'cov_lane_d\'@\'%\'');
        try {
            Database::purgeAll();
            Database::configure([
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => 'siro_cov_lane_d_oauth',
                'username' => 'cov_lane_d',
                'password' => 'cov-lane-d-test',
            ]);
            AuthorizationServer::createTables();
            $tables = Database::select("SHOW TABLES LIKE 'oauth_%'");
            $names = array_map(static fn (array $row): string => (string) array_values($row)[0], $tables);
            sort($names);
            // createTables() creates exactly these four (oauth_scopes is
            // seeded separately by ScopeRepository, owned by Lane C).
            $this->assertSame([
                'oauth_access_tokens',
                'oauth_auth_codes',
                'oauth_clients',
                'oauth_refresh_tokens',
            ], $names);
            // The MySQL DDL round-trips: a client can be created in MySQL too.
            $client = OAuthClient::create([
                'name' => 'Mysql Client',
                'redirect_uris' => ['http://127.0.0.1:18999/callback'],
                'grants' => ['client_credentials'],
                'scopes' => ['read'],
            ]);
            $this->assertNotSame('', $client['client_id']);
            $this->assertNotNull((new ClientRepository())->getClientEntity($client['client_id']));
        } finally {
            Database::purgeAll();
            $admin->exec('DROP DATABASE IF EXISTS siro_cov_lane_d_oauth');
            $admin->exec('DROP USER IF EXISTS \'cov_lane_d\'@\'%\'');
            $admin = null;
            $this->setUpOAuth2();
        }
    }

    public function testCreateTablesOnPgsql(): void
    {
        // Needs a local PostgreSQL cluster (installed for this round) and
        // `su postgres`. The framework's pgsql DSN defaults to
        // client_encoding=utf8mb4, which PostgreSQL rejects — pass
        // charset=UTF8 (the default-charset failure is a real bug in
        // DB/DatabaseInstance.php, outside this lane's files; reported
        // separately). Skipped when no local cluster is available.
        try {
            $this->runPsql('DROP DATABASE IF EXISTS siro_cov_lane_d_oauth');
            $this->runPsql('DROP ROLE IF EXISTS cov_lane_d');
            $this->runPsql('CREATE DATABASE siro_cov_lane_d_oauth');
            $this->runPsql("CREATE ROLE cov_lane_d LOGIN PASSWORD 'cov-lane-d-test'");
            $this->runPsql('ALTER DATABASE siro_cov_lane_d_oauth OWNER TO cov_lane_d');
        } catch (RuntimeException $e) {
            $this->markTestSkipped('PostgreSQL not available: ' . $e->getMessage());
        }
        try {
            Database::purgeAll();
            Database::configure([
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => 5432,
                'database' => 'siro_cov_lane_d_oauth',
                'username' => 'cov_lane_d',
                'password' => 'cov-lane-d-test',
                'charset' => 'UTF8',
            ]);
            AuthorizationServer::createTables();
            $tables = Database::select(
                "SELECT tablename FROM pg_tables WHERE schemaname = 'public' AND tablename LIKE 'oauth_%'"
            );
            $names = array_map(static fn (array $row): string => (string) $row['tablename'], $tables);
            sort($names);
            $this->assertSame([
                'oauth_access_tokens',
                'oauth_auth_codes',
                'oauth_clients',
                'oauth_refresh_tokens',
            ], $names);
            $client = OAuthClient::create([
                'name' => 'Pgsql Client',
                'redirect_uris' => ['http://127.0.0.1:18999/callback'],
                'grants' => ['client_credentials'],
                'scopes' => ['read'],
            ]);
            $this->assertNotSame('', $client['client_id']);
            $this->assertNotNull((new ClientRepository())->getClientEntity($client['client_id']));
        } finally {
            Database::purgeAll();
            try {
                $this->runPsql('DROP DATABASE IF EXISTS siro_cov_lane_d_oauth');
                $this->runPsql('DROP ROLE IF EXISTS cov_lane_d');
            } catch (RuntimeException) {
                // Best-effort cleanup; the database is throwaway.
            }
            $this->setUpOAuth2();
        }
    }

    private function runPsql(string $sql): void
    {
        $cmd = 'su postgres -c '
            . escapeshellarg('psql -v ON_ERROR_STOP=1 -c ' . escapeshellarg($sql));
        exec($cmd, $output, $code);
        if ($code !== 0) {
            throw new RuntimeException('psql failed (' . $sql . '): ' . implode("\n", $output));
        }
    }

    public function testConfigCoercesTtlValues(): void
    {
        $numeric = AuthorizationServer::config(['access_token_ttl' => '3600']);
        $this->assertSame(3600, $numeric['access_token_ttl']);
        $fallback = AuthorizationServer::config(['access_token_ttl' => ['not-a-number']]);
        $this->assertSame(3600, $fallback['access_token_ttl']);
        $int = AuthorizationServer::config(['access_token_ttl' => 120]);
        $this->assertSame(120, $int['access_token_ttl']);
    }

    public function testConfigNormalizesScopes(): void
    {
        $notArray = AuthorizationServer::config(['scopes' => 'read']);
        $this->assertSame(['read', 'write'], $notArray['scopes']);
        $empty = AuthorizationServer::config(['scopes' => [' ', '']]);
        $this->assertSame(['read', 'write'], $empty['scopes']);
        $custom = AuthorizationServer::config(['scopes' => [' Read ', 'WRITE', 'read']]);
        $this->assertSame(['read', 'write'], $custom['scopes']);
    }

    public function testConfigKeyPathPrefixesFileScheme(): void
    {
        $plain = AuthorizationServer::config(['private_key_path' => '/tmp/x.key']);
        $this->assertSame('file:///tmp/x.key', $plain['private_key']);
        $already = AuthorizationServer::config(['private_key_path' => 'file:///tmp/y.key']);
        $this->assertSame('file:///tmp/y.key', $already['private_key']);
    }

    public function testDefaultScopeFallsBackToFirstScope(): void
    {
        Config::set('oauth', ['default_scope' => '']);
        AuthorizationServer::resetConfigCache();
        try {
            $this->assertSame('read', AuthorizationServer::defaultScope());
            $this->assertSame(['read', 'write'], AuthorizationServer::defaultScopes());
        } finally {
            Config::reset();
            AuthorizationServer::resetConfigCache();
        }
    }

    public function testConfigIgnoresNonArrayFileConfig(): void
    {
        Config::set('oauth', 'not-an-array');
        AuthorizationServer::resetConfigCache();
        try {
            $config = AuthorizationServer::config();
            $this->assertSame(['read', 'write'], $config['scopes']);
            $this->assertNotSame('', $config['private_key']);
        } finally {
            Config::reset();
            AuthorizationServer::resetConfigCache();
        }
    }

    public function testPrivateConstructorIsCallableViaReflection(): void
    {
        $ref = new \ReflectionClass(AuthorizationServer::class);
        $ctor = $ref->getConstructor();
        $this->assertNotNull($ctor);
        $instance = $ref->newInstanceWithoutConstructor();
        $ctor->setAccessible(true);
        $ctor->invoke($instance);
        $this->assertInstanceOf(AuthorizationServer::class, $instance);
    }

    public function testCreateThrowsWithoutKeys(): void
    {
        $saved = [];
        foreach (
            ['OAUTH_PRIVATE_KEY', 'OAUTH_PRIVATE_KEY_PATH', 'OAUTH_PUBLIC_KEY', 'OAUTH_PUBLIC_KEY_PATH',
            'OAUTH_ENCRYPTION_KEY'] as $key
        ) {
            $saved[$key] = $_ENV[$key] ?? null;
            unset($_ENV[$key]);
            putenv($key);
        }
        Env::reset();
        AuthorizationServer::resetConfigCache();
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('not configured');
            AuthorizationServer::create();
        } finally {
            foreach ($saved as $key => $value) {
                if ($value !== null) {
                    $_ENV[$key] = $value;
                    putenv($key . '=' . $value);
                }
            }
            Env::reset();
            AuthorizationServer::resetConfigCache();
        }
    }

    public function testResourceServerThrowsWithoutPublicKey(): void
    {
        $saved = [];
        foreach (['OAUTH_PUBLIC_KEY', 'OAUTH_PUBLIC_KEY_PATH'] as $key) {
            $saved[$key] = $_ENV[$key] ?? null;
            unset($_ENV[$key]);
            putenv($key);
        }
        Env::reset();
        AuthorizationServer::resetConfigCache();
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('public key is not configured');
            AuthorizationServer::resourceServer();
        } finally {
            foreach ($saved as $key => $value) {
                if ($value !== null) {
                    $_ENV[$key] = $value;
                    putenv($key . '=' . $value);
                }
            }
            Env::reset();
            AuthorizationServer::resetConfigCache();
        }
    }

    public function testCreateAcceptsValidAndPlainStringEncryptionKeys(): void
    {
        $withDefuseKey = AuthorizationServer::create();
        $this->assertInstanceOf(LeagueAuthorizationServer::class, $withDefuseKey);
        $withPlainKey = AuthorizationServer::create(['encryption_key' => 'plain-string-key-for-tests']);
        $this->assertInstanceOf(LeagueAuthorizationServer::class, $withPlainKey);
        $resource = AuthorizationServer::resourceServer();
        $this->assertInstanceOf(LeagueResourceServer::class, $resource);
    }

    public function testHandleRevokeRequestRejectsUnauthenticatedClient(): void
    {
        $request = new Request('POST', '/oauth/revoke', [], ['Content-Type' => 'application/x-www-form-urlencoded'], [
            'token' => 'whatever',
        ]);
        $response = AuthorizationServer::handleRevokeRequest($request);
        $this->assertSame(401, $response->statusCode());
        $this->assertSame('invalid_client', $response->payload()['meta']['error_code']);
    }

    public function testHandleRevokeRequestRequiresToken(): void
    {
        $request = new Request('POST', '/oauth/revoke', [], ['Content-Type' => 'application/x-www-form-urlencoded'], [
            'client_id' => $this->oauthClient['client_id'],
            'client_secret' => $this->oauthClient['client_secret'],
        ]);
        $response = AuthorizationServer::handleRevokeRequest($request);
        $this->assertSame(400, $response->statusCode());
        $this->assertSame('invalid_request', $response->payload()['meta']['error_code']);
    }

    public function testHandleRevokeRequestWithBasicAuthAndGarbageTokenReturns200(): void
    {
        $basic = base64_encode($this->oauthClient['client_id'] . ':' . $this->oauthClient['client_secret']);
        $request = new Request('POST', '/oauth/revoke', [], [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Authorization' => 'Basic ' . $basic,
        ], ['token' => 'garbage-token', 'token_type_hint' => 'access_token']);
        $response = AuthorizationServer::handleRevokeRequest($request);
        $this->assertSame(200, $response->statusCode());
    }

    public function testHandleRevokeRequestWithGarbageRefreshTokenReturns200(): void
    {
        $request = new Request('POST', '/oauth/revoke', [], ['Content-Type' => 'application/x-www-form-urlencoded'], [
            'client_id' => $this->oauthClient['client_id'],
            'client_secret' => $this->oauthClient['client_secret'],
            'token' => 'not-a-real-refresh-token',
            'token_type_hint' => 'refresh_token',
        ]);
        $response = AuthorizationServer::handleRevokeRequest($request);
        $this->assertSame(200, $response->statusCode());
    }

    public function testHandleRevokeRequestIgnoresRefreshTokenForOtherClient(): void
    {
        $key = Key::loadFromAsciiSafeString(self::$oauthEncryptionKey);
        Database::execute(
            'INSERT INTO oauth_refresh_tokens (id, access_token_id, expires_at, revoked, created_at)'
            . ' VALUES (?, ?, ?, ?, ?)',
            ['cov-rt-other', 'cov-at-other', time() + 3600, 0, time()]
        );
        $encrypted = Crypto::encrypt(
            (string) json_encode(['client_id' => 'some-other-client', 'refresh_token_id' => 'cov-rt-other']),
            $key
        );
        $request = new Request('POST', '/oauth/revoke', [], ['Content-Type' => 'application/x-www-form-urlencoded'], [
            'client_id' => $this->oauthClient['client_id'],
            'client_secret' => $this->oauthClient['client_secret'],
            'token' => $encrypted,
            'token_type_hint' => 'refresh_token',
        ]);
        $response = AuthorizationServer::handleRevokeRequest($request);
        $this->assertSame(200, $response->statusCode());
        $rows = Database::select('SELECT revoked FROM oauth_refresh_tokens WHERE id = ?', ['cov-rt-other']);
        $this->assertSame(0, (int) $rows[0]['revoked']);
    }

    public function testHandleRevokeRequestIgnoresRefreshTokenWithoutId(): void
    {
        $key = Key::loadFromAsciiSafeString(self::$oauthEncryptionKey);
        $encrypted = Crypto::encrypt(
            (string) json_encode(['client_id' => $this->oauthClient['client_id']]),
            $key
        );
        $request = new Request('POST', '/oauth/revoke', [], ['Content-Type' => 'application/x-www-form-urlencoded'], [
            'client_id' => $this->oauthClient['client_id'],
            'client_secret' => $this->oauthClient['client_secret'],
            'token' => $encrypted,
            'token_type_hint' => 'refresh_token',
        ]);
        $response = AuthorizationServer::handleRevokeRequest($request);
        $this->assertSame(200, $response->statusCode());
    }

    public function testHandleRevokeRequestRevokesOwnedRefreshToken(): void
    {
        $key = Key::loadFromAsciiSafeString(self::$oauthEncryptionKey);
        Database::execute(
            'INSERT INTO oauth_refresh_tokens (id, access_token_id, expires_at, revoked, created_at)'
            . ' VALUES (?, ?, ?, ?, ?)',
            ['cov-rt-owned', 'cov-at-owned', time() + 3600, 0, time()]
        );
        $encrypted = Crypto::encrypt(
            (string) json_encode([
                'client_id' => $this->oauthClient['client_id'],
                'refresh_token_id' => 'cov-rt-owned',
            ]),
            $key
        );
        $request = new Request('POST', '/oauth/revoke', [], ['Content-Type' => 'application/x-www-form-urlencoded'], [
            'client_id' => $this->oauthClient['client_id'],
            'client_secret' => $this->oauthClient['client_secret'],
            'token' => $encrypted,
            'token_type_hint' => 'refresh_token',
        ]);
        $response = AuthorizationServer::handleRevokeRequest($request);
        $this->assertSame(200, $response->statusCode());
        $rows = Database::select('SELECT revoked FROM oauth_refresh_tokens WHERE id = ?', ['cov-rt-owned']);
        $this->assertSame(1, (int) $rows[0]['revoked']);
    }

    public function testHandleRevokeRequestRevokesOwnedAccessToken(): void
    {
        $response = $this->oauthTokenRequest([
            'grant_type' => 'client_credentials',
            'client_id' => $this->oauthClient['client_id'],
            'client_secret' => $this->oauthClient['client_secret'],
            'scope' => 'read',
        ]);
        $this->assertSame(200, $response->statusCode());
        /** @var array<string, mixed> $payload */
        $payload = $response->payload();
        $this->assertIsString($payload['access_token'] ?? null);
        /** @var string $accessToken */
        $accessToken = $payload['access_token'];
        $claims = self::decodeJwtPayload($accessToken);
        $this->assertIsString($claims['jti'] ?? null);

        $request = new Request('POST', '/oauth/revoke', [], ['Content-Type' => 'application/x-www-form-urlencoded'], [
            'client_id' => $this->oauthClient['client_id'],
            'client_secret' => $this->oauthClient['client_secret'],
            'token' => $accessToken,
            'token_type_hint' => 'access_token',
        ]);
        $revoked = AuthorizationServer::handleRevokeRequest($request);
        $this->assertSame(200, $revoked->statusCode());
        $rows = Database::select('SELECT revoked FROM oauth_access_tokens WHERE id = ?', [$claims['jti']]);
        $this->assertSame(1, (int) $rows[0]['revoked']);
    }

    public function testValidateRequestEmptyBearerReturnsNull(): void
    {
        // Two spaces: the regex captures a single space, which trims to ''.
        $request = new Request('GET', '/api/x', [], ['Authorization' => 'Bearer  ']);
        $this->assertNull(AuthorizationServer::validateRequest($request));
        $noHeader = new Request('GET', '/api/x');
        $this->assertNull(AuthorizationServer::validateRequest($noHeader));
    }

    public function testValidateRequestFallsBackToCoreJwt(): void
    {
        $token = JWT::encodeAccess(5, 1);
        $request = new Request('GET', '/api/x', [], ['Authorization' => 'Bearer ' . $token]);
        $context = AuthorizationServer::validateRequest($request);
        $this->assertIsArray($context);
        $this->assertSame('jwt', $context['source']);
        $this->assertSame(5, $context['user_id']);
    }

    public function testFrameworkResponseFromPsrPlainText(): void
    {
        $psr = $this->psrResponse('plain body', 200, 'text/plain');
        $response = AuthorizationServer::frameworkResponseFromPsr($psr);
        $this->assertSame(200, $response->statusCode());
        $this->assertSame([], $response->payload());
    }

    public function testFrameworkResponseFromPsrJson(): void
    {
        $psr = $this->psrResponse('{"ok":true}', 201, 'application/json');
        $response = AuthorizationServer::frameworkResponseFromPsr($psr);
        $this->assertSame(201, $response->statusCode());
        $this->assertSame(['ok' => true], $response->payload());
    }

    private function psrResponse(string $body, int $status, string $contentType): DiactorosResponse
    {
        $stream = new Stream('php://temp', 'r+');
        $stream->write($body);
        return new DiactorosResponse($stream, $status, ['Content-Type' => $contentType]);
    }

    public function testPsrRequestFromFrameworkKeepsQuery(): void
    {
        $request = new Request('GET', '/oauth/authorize', ['client_id' => 'abc', 'x' => '1']);
        $psr = AuthorizationServer::psrRequestFromFramework($request);
        $this->assertSame(['client_id' => 'abc', 'x' => '1'], $psr->getQueryParams());
        $this->assertSame('http://localhost/oauth/authorize?client_id=abc&x=1', (string) $psr->getUri());
    }
}
