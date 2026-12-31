<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../config/site_setting_and_config.php';
require_once __DIR__ . '/../../modules/config_cipher.php';
require_once __DIR__ . '/../../modules/AsyncQueue.php';

/**
 * §6 wiring: encrypted zernio_config layer inside api_key()'s chain
 * (constant -> env -> encrypted -> site_settings), and async_job_queue
 * retry_after mirroring on failure.
 */
#[RequiresPhpExtension('pdo_mysql')]
final class EncryptedConfigTest extends TestCase
{
    private string $masterKey;
    private ?int $tempUserId = null;

    protected function setUp(): void
    {
        $this->masterKey = base64_encode(random_bytes(32));
        putenv('ZERNIO_CONFIG_MASTER_KEY=' . $this->masterKey);
    }

    protected function tearDown(): void
    {
        putenv('ZERNIO_CONFIG_MASTER_KEY');
        try {
            db()->delete('zernio_config', "key_name LIKE 'test_enc_%'");
            db()->delete('async_job_queue', "subject_key LIKE 'test-enc-%'");
            if (!empty($this->tempUserId)) {
                db()->delete('users', 'id = ?', [$this->tempUserId]);
            }
        } catch (\Throwable $e) {
            // tables may not exist on a pre-migration test DB — nothing to clean
        }
        parent::tearDown();
    }

    public function testSecretStoreRoundTripAndApiKeyLayer(): void
    {
        $this->assertTrue(config_secret_set('test_enc_key', 'enc-value-123'));
        $this->assertSame('enc-value-123', config_secret_get('test_enc_key'));
        // api_key() resolves the encrypted row when constant/env are empty.
        $this->assertSame('enc-value-123', api_key('TEST_ENC_CONST_UNDEFINED_X', 'test_enc_key', 'fallback'));
        // overwrite keeps one row, new value wins
        $this->assertTrue(config_secret_set('test_enc_key', 'enc-value-456'));
        $this->assertSame('enc-value-456', config_secret_get('test_enc_key'));
    }

    public function testNoMasterKeySkipsEncryptedLayerWithoutThrowing(): void
    {
        config_secret_set('test_enc_key', 'enc-value-123');
        putenv('ZERNIO_CONFIG_MASTER_KEY');
        $this->assertNull(config_secret_get('test_enc_key'));
        $this->assertSame('fallback', api_key('TEST_ENC_CONST_UNDEFINED_X', 'test_enc_key', 'fallback'));
    }

    public function testFailJobSetsRetryAfterOnTransientFailure(): void
    {
        $this->tempUserId = (int)db()->insert('users', [
            'email'      => 'enc_' . bin2hex(random_bytes(6)) . '@test.local',
            'full_name'  => 'Encrypted Config Tester',
            'status'     => 'active',
            'ad_credits' => 0,
            'ai_credits' => 0,
        ]);
        $jobId = AsyncQueue::push($this->tempUserId, 'zernio_toggle_status', ['x' => 1], null, 'test-enc-retry-' . bin2hex(random_bytes(3)));
        $this->assertGreaterThan(0, $jobId);

        $job = db()->fetchOne('SELECT * FROM async_job_queue WHERE id = ?', [$jobId]);
        $m = new \ReflectionMethod(AsyncQueue::class, 'failJob'); // accessible by default since PHP 8.1
        $m->invoke(null, $job, new \RuntimeException('transient upstream 503'), static function (): void {});

        $after = db()->fetchOne('SELECT status, scheduled_at, retry_after FROM async_job_queue WHERE id = ?', [$jobId]);
        $this->assertSame('pending', $after['status']);
        $this->assertNotEmpty($after['retry_after']);
        $this->assertSame($after['scheduled_at'], $after['retry_after']);
    }
}
