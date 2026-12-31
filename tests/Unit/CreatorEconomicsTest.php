<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../modules/ThirdPartyGateway.php';

/**
 * Economics builder contract (OpenAPI oneOf variants verified 2026-12-31):
 * only documented fields per type are emitted; required fields refuse
 * loudly instead of sending a guessable payload to the gateway.
 */
final class CreatorEconomicsTest extends TestCase
{
    public function testPerPost(): void
    {
        $e = ThirdPartyGateway::buildCreatorEconomics('per_post', [
            'per_approved_post_cents' => 500, 'budget_cents' => 100000,
        ]);
        $this->assertSame(['type' => 'per_post', 'budgetCents' => 100000, 'perApprovedPostCents' => 500], $e);
    }

    public function testCpmDefaultsMetricViews(): void
    {
        $e = ThirdPartyGateway::buildCreatorEconomics('cpm', [
            'rate_per_1k_cents' => 250, 'min_views_to_earn' => 1000, 'budget_cents' => 50000,
        ]);
        $this->assertSame('views', $e['metric']);
        $this->assertSame(250, $e['ratePer1kCents']);
    }

    public function testRetainerRequiresPeriod(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ThirdPartyGateway::buildCreatorEconomics('retainer', [
            'amount_cents' => 10000, 'required_approved_posts' => 4, 'budget_cents' => 100000,
        ]);
    }

    public function testCommissionNeedsAnEarnMechanism(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ThirdPartyGateway::buildCreatorEconomics('commission', ['budget_cents' => 100000]);
    }

    public function testUnknownTypeRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ThirdPartyGateway::buildCreatorEconomics('lottery', ['budget_cents' => 1]);
    }

    public function testMissingRequiredFieldRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ThirdPartyGateway::buildCreatorEconomics('pool', ['budget_cents' => 1000]);
    }

    public function testSimulatorShapes(): void
    {
        $list = ThirdPartyGateway::listCreatorCampaigns(['limit' => 5]);
        $this->assertTrue($list['success'] ?? false);
        $this->assertNotEmpty($list['data']['simulated'] ?? null);

        $created = ThirdPartyGateway::createCreatorCampaign('profile_x', 'Test', 'Brand', [
            'economics' => ThirdPartyGateway::buildCreatorEconomics('pool', ['budget_cents' => 1000, 'min_views_to_qualify' => 100]),
        ]);
        $this->assertTrue($created['success'] ?? false);
        $this->assertNotEmpty($created['data']['simulated'] ?? null);
        $this->assertSame(201, (int)($created['status_code'] ?? 0));
    }
}
