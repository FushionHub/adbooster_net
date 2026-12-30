<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../modules/config_cipher.php';
require_once __DIR__ . '/../../config/schema_guard.php';

/**
 * Master prompt §6/§8 foundation: AES-256-GCM config cipher (fail-closed,
 * no plaintext fallback) and the SchemaGuard declarations for the new
 * foundation objects (zernio_config, zernio_profiles, audit_logs,
 * ai_autopilot_configs, async_job_queue traceability columns).
 */
final class ConfigCipherTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('ZERNIO_CONFIG_MASTER_KEY');
        unset($_ENV['ZERNIO_CONFIG_MASTER_KEY'], $_SERVER['ZERNIO_CONFIG_MASTER_KEY']);
        parent::tearDown();
    }

    public function testMissingMasterKeyFailsClosed(): void
    {
        putenv('ZERNIO_CONFIG_MASTER_KEY');
        $this->assertFalse(ConfigCipher::isConfigured());
        $this->expectException(\RuntimeException::class);
        ConfigCipher::encrypt('secret');
    }

    public function testMalformedMasterKeyFailsClosed(): void
    {
        putenv('ZERNIO_CONFIG_MASTER_KEY=' . base64_encode('too-short'));
        $this->assertFalse(ConfigCipher::isConfigured());
        $this->expectException(\RuntimeException::class);
        ConfigCipher::decrypt('eA==', 'eA==', 'eA==');
    }

    public function testRoundTrip(): void
    {
        putenv('ZERNIO_CONFIG_MASTER_KEY=' . base64_encode(random_bytes(32)));
        $this->assertTrue(ConfigCipher::isConfigured());
        $parts = ConfigCipher::encrypt('zernio-api-key-value');
        $this->assertSame('zernio-api-key-value', ConfigCipher::decrypt($parts['ciphertext'], $parts['nonce'], $parts['tag']));
        // Nonces are random per encryption.
        $parts2 = ConfigCipher::encrypt('zernio-api-key-value');
        $this->assertNotSame($parts['nonce'], $parts2['nonce']);
    }

    public function testTamperedCiphertextDecryptsToNull(): void
    {
        putenv('ZERNIO_CONFIG_MASTER_KEY=' . base64_encode(random_bytes(32)));
        $parts = ConfigCipher::encrypt('secret');
        $tampered = base64_encode(strrev((string)base64_decode($parts['ciphertext'], true)));
        $this->assertNull(ConfigCipher::decrypt($tampered, $parts['nonce'], $parts['tag']));
    }

    public function testWrongKeyDecryptsToNull(): void
    {
        putenv('ZERNIO_CONFIG_MASTER_KEY=' . base64_encode(random_bytes(32)));
        $parts = ConfigCipher::encrypt('secret');
        putenv('ZERNIO_CONFIG_MASTER_KEY=' . base64_encode(random_bytes(32)));
        $this->assertNull(ConfigCipher::decrypt($parts['ciphertext'], $parts['nonce'], $parts['tag']));
    }

    public function testSchemaGuardDeclaresFoundationObjects(): void
    {
        $tables = (new \ReflectionClass(SchemaGuard::class))->getConstant('TABLES');
        foreach (['zernio_config', 'zernio_profiles', 'audit_logs', 'ai_autopilot_configs'] as $table) {
            $this->assertArrayHasKey($table, $tables, "SchemaGuard TABLES missing {$table}");
            $this->assertStringContainsString('ENGINE=InnoDB', $tables[$table]);
            $this->assertStringContainsString('utf8mb4', $tables[$table]);
        }
        $columns = (new \ReflectionClass(SchemaGuard::class))->getConstant('COLUMNS');
        $this->assertArrayHasKey('zernio_job_id', $columns['async_job_queue'] ?? []);
        $this->assertArrayHasKey('retry_after', $columns['async_job_queue'] ?? []);
    }
}
