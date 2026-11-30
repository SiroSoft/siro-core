<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Ai\Budget\BudgetTracker;
use Siro\Core\Auth\JWT;
use Siro\Core\Env;

// The C6 test below instantiates DocsHighAudit2Test directly; load it so
// this file also passes standalone (in full-suite runs it is already
// loaded and require_once is a no-op). Without this, the file errors
// when run on its own (QC catch on the assembly tree).
require_once __DIR__ . '/DocsHighAudit2Test.php';

/**
 * Regression tests for audit #3 R1B C5, C6, C8 (budget-jwt lane).
 *
 * Each test FAILs on base 6c9cb12 and PASSes after the fix:
 * - C5: rotateKey('tiny') was accepted, bumped the version to 2, and
 *   bricked JWT entirely (old + new tokens rejected as too weak).
 * - C6: DocsHighAudit2Test::tearDown() restored JWT_ALGORITHM as ''
 *   instead of unsetting it, so a combined
 *   `DocsHighAudit2Test|JWTTest` run went 82 tests / 40 errors /
 *   9 failures. This file pins the tearDown contract directly and
 *   the combined run is the end-to-end proof.
 * - C8: settle() trusted its $reservedTokens argument —
 *   settle(-5, 100) with no reserve minted 100 tokens, and
 *   reserve(10) + settle(100, 500) charged 410 instead of 500.
 */
final class Audit3BudgetJwtTest extends TestCase
{
    private string $storePath = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->storePath = sys_get_temp_dir() . '/siro_audit3_budgetjwt_' . uniqid('', true) . '.json';
    }

    protected function tearDown(): void
    {
        if ($this->storePath !== '' && is_file($this->storePath)) {
            unlink($this->storePath);
        }
        JWT::reset();
        parent::tearDown();
    }

    private function setJwtEnv(string $secret, string $keyVersion = '1'): void
    {
        $_ENV['JWT_SECRET'] = $secret;
        putenv('JWT_SECRET=' . $secret);
        $_ENV['JWT_KEY_VERSION'] = $keyVersion;
        putenv('JWT_KEY_VERSION=' . $keyVersion);
        $_ENV['JWT_PREVIOUS_SECRET'] = '';
        putenv('JWT_PREVIOUS_SECRET=');
        $_ENV['JWT_ALGORITHM'] = 'HS256';
        putenv('JWT_ALGORITHM=HS256');
        JWT::reset();
        JWT::setKeyVersion($keyVersion);
    }

    // =========================================================================
    // C5 — rotateKey() validates the new secret before mutating state
    // =========================================================================

    public function testRotateKeyRejectsWeakNewSecretWithoutMutatingState(): void
    {
        $old = 'a3bj_old_secret_32_chars_long_for_test!';
        $this->setJwtEnv($old, '1');
        $oldToken = JWT::encodeAccess(42, 1);

        foreach (['tiny', 'short', 'change_this_please_set_a_secret', ''] as $weak) {
            try {
                JWT::rotateKey($weak);
                $this->fail("rotateKey() must reject weak secret '{$weak}'");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('too weak', $e->getMessage());
            }
            $this->assertSame('1', JWT::getKeyVersion(), 'version must not bump on a failed rotation');
            $this->assertSame($old, Env::get('JWT_SECRET'), 'secret must not change on a failed rotation');
            $this->assertSame(42, JWT::decode($oldToken)['sub'], 'old tokens must keep verifying');
            $this->assertSame(43, JWT::decode(JWT::encodeAccess(43, 1))['sub'], 'new tokens must keep minting');
        }
    }

    public function testRotateKeyWithWeakSecretDoesNotTouchEnvFile(): void
    {
        $old = 'a3bj_old_secret_32_chars_long_for_test!';
        $this->setJwtEnv($old, '1');
        $envPath = sys_get_temp_dir() . '/siro_audit3_budgetjwt_' . uniqid('', true) . '.env';
        file_put_contents($envPath, "JWT_SECRET={$old}\nJWT_KEY_VERSION=1\n");
        try {
            JWT::rotateKey('tiny', $envPath);
            $this->fail('rotateKey() must reject a weak secret');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('too weak', $e->getMessage());
        }
        $this->assertSame(
            "JWT_SECRET={$old}\nJWT_KEY_VERSION=1\n",
            (string) file_get_contents($envPath),
            '.env file must be untouched by a failed rotation'
        );
        unlink($envPath);
    }

    public function testRotateKeyStillAcceptsStrongSecret(): void
    {
        $old = 'a3bj_old_secret_32_chars_long_for_test!';
        $new = 'a3bj_new_secret_32_chars_long_for_test!';
        $this->setJwtEnv($old, '1');
        $oldToken = JWT::encodeAccess(42, 1);

        JWT::rotateKey($new);

        $this->assertSame('2', JWT::getKeyVersion());
        $this->assertSame($new, Env::get('JWT_SECRET'));
        $this->assertSame(42, JWT::decode($oldToken)['sub']);
        $this->assertSame(43, JWT::decode(JWT::encodeAccess(43, 1))['sub']);
    }

    // =========================================================================
    // C6 — DocsHighAudit2Test tearDown() must not leave JWT_ALGORITHM=''
    // =========================================================================

    public function testDocsHighAudit2TearDownRestoresUnsetJwtAlgorithm(): void
    {
        // The bootstrap never sets JWT_ALGORITHM, so it must be unset
        // after DocsHighAudit2Test's tearDown — not '' (an empty string
        // in $_ENV makes Env::get() return '' instead of the HS256
        // default and breaks every later JWT test in the process).
        unset($_ENV['JWT_ALGORITHM'], $_SERVER['JWT_ALGORITHM']);
        putenv('JWT_ALGORITHM');
        JWT::reset();
        $this->assertFalse(getenv('JWT_ALGORITHM'), 'precondition: JWT_ALGORITHM unset');

        $other = new DocsHighAudit2Test('testChangelogNoLongerClaimsJsonlAuditLogForAgent');
        $setUp = new \ReflectionMethod(DocsHighAudit2Test::class, 'setUp');
        $setUp->setAccessible(true);
        $tearDown = new \ReflectionMethod(DocsHighAudit2Test::class, 'tearDown');
        $tearDown->setAccessible(true);
        $setUp->invoke($other);
        $tearDown->invoke($other);

        $this->assertFalse(getenv('JWT_ALGORITHM'), 'tearDown left JWT_ALGORITHM set in environ');
        $this->assertArrayNotHasKey('JWT_ALGORITHM', $_ENV, 'tearDown left $_ENV[JWT_ALGORITHM] set');
        $this->assertSame('HS256', Env::get('JWT_ALGORITHM', 'HS256'));

        // End-to-end: JWT works again in this process after the teardown.
        $this->setJwtEnv('a3bj_c6_secret_32_chars_long_for_test!', '1');
        $this->assertSame(7, JWT::decode(JWT::encodeAccess(7, 1))['sub']);

        // Leave the process as the bootstrap left it: JWT_ALGORITHM
        // unset, bootstrap placeholder secret, no previous secret.
        unset($_ENV['JWT_ALGORITHM'], $_SERVER['JWT_ALGORITHM']);
        putenv('JWT_ALGORITHM');
        $_ENV['JWT_SECRET'] = 'placeholder_jwt_secret_for_tests_only_0000';
        putenv('JWT_SECRET=placeholder_jwt_secret_for_tests_only_0000');
        unset($_ENV['JWT_KEY_VERSION'], $_ENV['JWT_PREVIOUS_SECRET']);
        putenv('JWT_KEY_VERSION');
        putenv('JWT_PREVIOUS_SECRET');
        JWT::reset();
    }

    // =========================================================================
    // C8 — settle() only reconciles tokens this instance reserved
    // =========================================================================

    public function testSettleWithoutReserveAddsNothing(): void
    {
        $tracker = new BudgetTracker(1000, $this->storePath);

        $tracker->settle(-5, ['total_tokens' => 100]);
        $this->assertSame(0, $tracker->usedToday(), 'settle with no reserve minted tokens');

        $tracker->settle(50, ['total_tokens' => 500]);
        $this->assertSame(0, $tracker->usedToday(), 'settle with no reserve minted tokens');

        $tracker->settle(0, ['total_tokens' => 0]);
        $this->assertSame(0, $tracker->usedToday());
    }

    public function testSettleWithOverClaimedReservationChargesActualInFull(): void
    {
        $tracker = new BudgetTracker(1000, $this->storePath);

        $tracker->reserve(10);
        $tracker->settle(100, ['total_tokens' => 500]);
        // Base charged 410 (500 - 100 claimed + 10 reserved); the real
        // usage is 500 and only 10 was ever reserved, so 500 is due.
        $this->assertSame(500, $tracker->usedToday());
    }

    public function testSettleSameReservationTwiceCannotDoubleCharge(): void
    {
        $tracker = new BudgetTracker(1000, $this->storePath);

        $tracker->reserve(10);
        $tracker->settle(10, ['total_tokens' => 500]);
        $this->assertSame(500, $tracker->usedToday());

        // The reservation was consumed by the first settle; the second
        // settle has nothing to reconcile and must be a no-op.
        // (Base charged another 500 here, ending at 1000.)
        $tracker->settle(10, ['total_tokens' => 500]);
        $this->assertSame(500, $tracker->usedToday());
    }

    public function testSettleBelowReservationKeepsFloor(): void
    {
        // N1 regression: the C8 ledger must not change the settle
        // floor — a successful call is charged at least its estimate.
        $tracker = new BudgetTracker(1000, $this->storePath);

        $tracker->reserve(10);
        $tracker->settle(10, ['total_tokens' => 8]);
        $this->assertSame(10, $tracker->usedToday());

        $tracker->reserve(5);
        $tracker->settle(5, ['total_tokens' => 0]);
        $this->assertSame(15, $tracker->usedToday());

        $tracker->reserve(10);
        $tracker->settle(10, ['total_tokens' => 12]);
        $this->assertSame(27, $tracker->usedToday());
    }

    public function testSettleOnDifferentInstanceIsIgnored(): void
    {
        // The ledger is per-instance: a reservation made on one
        // tracker cannot be settled on another, even on the same
        // store file. Reserve and settle must be paired on one
        // tracker (Agent and ChatSession already do this).
        $first = new BudgetTracker(1000, $this->storePath);
        $second = new BudgetTracker(1000, $this->storePath);

        $first->reserve(10);
        $this->assertSame(10, $second->usedToday(), 'counter is shared through the store file');

        $second->settle(10, ['total_tokens' => 500]);
        $this->assertSame(10, $first->usedToday(), 'settle on a non-reserving instance must be a no-op');

        $first->settle(10, ['total_tokens' => 500]);
        $this->assertSame(500, $first->usedToday(), 'the reserving instance still settles normally');
    }
}
