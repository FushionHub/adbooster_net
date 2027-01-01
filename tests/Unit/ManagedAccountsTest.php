<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../modules/ThirdPartyGateway.php';
require_once __DIR__ . '/../../modules/capability_matrix.php';

/**
 * Managed-accounts builder + capability matrix contract (spec-verified):
 * only documented fields are emitted; required fields refuse loudly;
 * every network row carries honest status labels.
 */
final class ManagedAccountsTest extends TestCase
{
    public function testBuilderEmitsSpecFieldsOnly(): void
    {
        $body = ThirdPartyGateway::buildManagedOnboardingBody([
            'legal_name' => 'Acme Coffee LLC', 'website' => 'https://acme.test',
            'platform' => 'googleads', 'entity_type' => 'business', 'industry' => 'ecommerce',
            'country' => 'NG', 'currency' => 'USD', 'accept_fee' => true,
            'evil_injected' => 'drop-me',
        ], 'profile_1');
        $this->assertSame('profile_1', $body['profileId']);
        $this->assertSame('Acme Coffee LLC', $body['legalName']);
        $this->assertSame('googleads', $body['platform']);
        $this->assertSame('Africa/Lagos', $body['timeZone']);
        $this->assertTrue($body['acceptFee']);
        $this->assertArrayNotHasKey('evil_injected', $body);
        $this->assertArrayNotHasKey('legal_name', $body);
    }

    public function testBuilderRefusesMissingRequiredAndBadPlatform(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ThirdPartyGateway::buildManagedOnboardingBody(['legal_name' => 'X', 'website' => 'https://x.test', 'platform' => 'myspaceads'], 'p1');
    }

    public function testBuilderRefusesEmptyProfile(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ThirdPartyGateway::buildManagedOnboardingBody([
            'legal_name' => 'X', 'website' => 'https://x.test', 'platform' => 'googleads',
        ], '');
    }

    public function testSimulatorShapes(): void
    {
        $list = ThirdPartyGateway::listManagedAdAccounts(['profile_id' => 'p1']);
        $this->assertTrue($list['success'] ?? false);
        $this->assertNotEmpty($list['data']['simulated'] ?? null);

        $created = ThirdPartyGateway::createManagedOnboarding(
            ThirdPartyGateway::buildManagedOnboardingBody([
                'legal_name' => 'Acme', 'website' => 'https://acme.test', 'platform' => 'tiktokads',
            ], 'profile_1')
        );
        $this->assertTrue($created['success'] ?? false);
        $this->assertNotEmpty($created['data']['simulated'] ?? null);
    }

    public function testCapabilityMatrixCoversNetworksHonestly(): void
    {
        $rows = CapabilityMatrix::networks();
        $this->assertCount(14, $rows);
        $byName = [];
        foreach ($rows as $r) {
            $byName[$r['network']] = $r;
            foreach (['organic', 'own_ads', 'managed_ads'] as $k) {
                $this->assertArrayHasKey($r[$k], CapabilityMatrix::STATUS_LABELS, "{$r['network']} {$k}");
            }
        }
        // Zernio's own product page: Meta managed = coming soon; Google managed = available.
        $this->assertSame('coming_soon', $byName['Meta (Facebook & Instagram)']['managed_ads']);
        $this->assertSame('live', $byName['Google Ads']['managed_ads']);
        $this->assertSame('unavailable', $byName['Snapchat']['organic']);
    }
}
