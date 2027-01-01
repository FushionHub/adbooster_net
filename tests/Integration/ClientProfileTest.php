<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/ThirdPartyGateway.php';

/**
 * Per-client agency Zernio profiles: in sandbox the provisioner must
 * return the simulated sentinel and persist NOTHING (fail-closed);
 * cached lookups stay null. Schema guard must add the client_id column
 * and scoped unique index idempotently.
 */
#[RequiresPhpExtension('pdo_mysql')]
final class ClientProfileTest extends TestCase
{
    private $previousSandbox;

    protected function setUp(): void
    {
        $this->previousSandbox = getenv('ADBOOSTER_FORCE_SANDBOX');
        putenv('ADBOOSTER_FORCE_SANDBOX=1');
    }

    protected function tearDown(): void
    {
        if ($this->previousSandbox === false) {
            putenv('ADBOOSTER_FORCE_SANDBOX');
        } else {
            putenv('ADBOOSTER_FORCE_SANDBOX=' . $this->previousSandbox);
        }
        parent::tearDown();
    }

    public function testSandboxClientProfileIsSentinelAndNeverCached(): void
    {
        $id = ThirdPartyGateway::ensureZernioClientProfileId(999001, 888001, 'organic');
        $this->assertSame('sim_profile', $id);
        $this->assertNull(ThirdPartyGateway::cachedClientProfileId(999001, 888001, 'organic'));
        $row = db()->fetchOne(
            "SELECT id FROM zernio_profiles WHERE user_id = 999001 AND client_id = 888001 LIMIT 1"
        );
        $this->assertEmpty($row, 'sandbox profile must never be persisted');
    }

    public function testZeroIdsFailClosed(): void
    {
        $this->assertSame('sim_profile', ThirdPartyGateway::ensureZernioClientProfileId(0, 888001, 'organic'));
        $this->assertSame('sim_profile', ThirdPartyGateway::ensureZernioClientProfileId(999001, 0, 'organic'));
        $this->assertNull(ThirdPartyGateway::cachedClientProfileId(0, 0, 'organic'));
    }

    public function testSchemaHasClientScopeColumnAndIndex(): void
    {
        $pdo = db()->getConnection();
        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.columns
              WHERE table_schema = DATABASE() AND table_name = 'zernio_profiles' AND column_name = 'client_id'"
        );
        $stmt->execute();
        $this->assertSame(1, (int)$stmt->fetchColumn());

        $stmt = $pdo->prepare(
            "SELECT COUNT(*) FROM information_schema.statistics
              WHERE table_schema = DATABASE() AND table_name = 'zernio_profiles' AND index_name = 'idx_zernio_profiles_client'"
        );
        $stmt->execute();
        // One statistics row per indexed column (user_id, client_id, journey).
        $this->assertSame(3, (int)$stmt->fetchColumn());
    }
}
