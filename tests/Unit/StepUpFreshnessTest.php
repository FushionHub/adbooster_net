<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../modules/step_up.php';

/**
 * Master prompt §8 freshness rules: step-up proofs expire after 20
 * minutes, a proof minted for one action does not authorize another,
 * the legacy admin_2fa_verified = 1 stamp is never fresh, and
 * impersonation blocks expire (legacy blocks without expires_at too).
 */
final class StepUpFreshnessTest extends TestCase
{
    private int $now = 1800000000;

    public function testFreshStepUpForSameAction(): void
    {
        $s = ['step_up_verified' => $this->now - 60, 'step_up_for' => 'disable_2fa'];
        $this->assertTrue(step_up_is_fresh($s, $this->now, 'disable_2fa'));
        $this->assertFalse(step_up_is_fresh($s, $this->now, 'rotate_gateway_keys'));
    }

    public function testStaleStepUpIsNotFresh(): void
    {
        $s = ['step_up_verified' => $this->now - STEP_UP_WINDOW_SECONDS - 1, 'step_up_for' => 'disable_2fa'];
        $this->assertFalse(step_up_is_fresh($s, $this->now, 'disable_2fa'));
    }

    public function testGenericFreshnessWithoutAction(): void
    {
        $s = ['step_up_verified' => $this->now - 10];
        $this->assertTrue(step_up_is_fresh($s, $this->now));
    }

    public function testAdminChallengeCountsAsFreshGenericProof(): void
    {
        $s = ['admin_2fa_verified' => $this->now - 300];
        $this->assertTrue(step_up_is_fresh($s, $this->now, 'anything'));
    }

    public function testLegacyLiteralOneIsNeverFresh(): void
    {
        $this->assertFalse(step_up_is_fresh(['admin_2fa_verified' => 1], $this->now));
        $this->assertFalse(step_up_is_fresh([], $this->now));
        $this->assertFalse(step_up_is_fresh(['step_up_verified' => $this->now + 9999], $this->now));
    }

    public function testImpersonationExpiry(): void
    {
        $this->assertFalse(impersonation_is_expired(['expires_at' => $this->now + 60], $this->now));
        $this->assertTrue(impersonation_is_expired(['expires_at' => $this->now - 1], $this->now));
        $this->assertTrue(impersonation_is_expired(['id' => 1, 'name' => 'Admin'], $this->now));
    }
}
