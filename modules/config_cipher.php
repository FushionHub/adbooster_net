<?php
declare(strict_types=1);

/**
 * ConfigCipher — AES-256-GCM encryption for secrets stored in the database
 * (master prompt §6/§8: `zernio_config` table, encrypted at rest).
 *
 * The master key lives OUTSIDE the database and the web root: environment
 * variable `ZERNIO_CONFIG_MASTER_KEY` (base64 of 32 random bytes), or the
 * `ZERNIO_CONFIG_MASTER_KEY` constant from config/keys.local.php. Generate
 * one with: php -r 'echo base64_encode(random_bytes(32));'
 *
 * Fail-closed by design: with no usable master key, encrypt()/decrypt()
 * throw instead of falling back to plaintext. Callers that must keep
 * working without a master key (legacy plaintext site_settings chain)
 * check isConfigured() first and only use this class when it is true.
 * Plaintext is never logged.
 */
final class ConfigCipher
{
    private const CIPHER = 'aes-256-gcm';
    private const KEY_BYTES = 32;
    private const NONCE_BYTES = 12;

    /** Raw 32-byte key, or null when no valid one is configured. */
    public static function masterKey(): ?string
    {
        $encoded = '';
        if (defined('ZERNIO_CONFIG_MASTER_KEY') && (string)constant('ZERNIO_CONFIG_MASTER_KEY') !== '') {
            $encoded = (string)constant('ZERNIO_CONFIG_MASTER_KEY');
        } else {
            $env = getenv('ZERNIO_CONFIG_MASTER_KEY');
            if (is_string($env) && $env !== '') {
                $encoded = $env;
            }
        }
        if ($encoded === '') {
            return null;
        }
        $raw = base64_decode($encoded, true);
        if ($raw === false || strlen($raw) !== self::KEY_BYTES) {
            return null;
        }
        return $raw;
    }

    public static function isConfigured(): bool
    {
        return self::masterKey() !== null;
    }

    /**
     * @return array{ciphertext:string, nonce:string, tag:string} base64 parts
     * @throws RuntimeException when no valid master key is configured
     */
    public static function encrypt(string $plaintext): array
    {
        $key = self::masterKey();
        if ($key === null) {
            throw new \RuntimeException('ZERNIO_CONFIG_MASTER_KEY is not configured (base64 of 32 bytes).');
        }
        $nonce = random_bytes(self::NONCE_BYTES);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($ciphertext === false) {
            throw new \RuntimeException('Encryption failed.');
        }
        return [
            'ciphertext' => base64_encode($ciphertext),
            'nonce'      => base64_encode($nonce),
            'tag'        => base64_encode($tag),
        ];
    }

    /**
     * @return string|null plaintext, or null when undecryptable (wrong key,
     *         tampered ciphertext/tag) — never a partial/garbled value.
     * @throws RuntimeException when no valid master key is configured
     */
    public static function decrypt(string $ciphertextB64, string $nonceB64, string $tagB64): ?string
    {
        $key = self::masterKey();
        if ($key === null) {
            throw new \RuntimeException('ZERNIO_CONFIG_MASTER_KEY is not configured (base64 of 32 bytes).');
        }
        $ciphertext = base64_decode($ciphertextB64, true);
        $nonce = base64_decode($nonceB64, true);
        $tag = base64_decode($tagB64, true);
        if ($ciphertext === false || $nonce === false || $tag === false) {
            return null;
        }
        $plain = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag);
        return $plain === false ? null : $plain;
    }
}

/**
 * Encrypted secret store over the `zernio_config` table (SchemaGuard).
 * Key names match the site_settings keys they supersede (e.g.
 * 'zernio_api_key', 'zernio_webhook_secret') so api_key() can slot this
 * layer into its existing resolution chain. Both helpers never throw
 * into callers: get returns null and set returns false (logged) on any
 * failure — missing table, missing master key, tampered ciphertext.
 */
if (!function_exists('config_secret_get')) {
    function config_secret_get(string $keyName): ?string
    {
        try {
            if (!ConfigCipher::isConfigured() || !function_exists('db')) {
                return null;
            }
            $row = db()->fetchOne(
                'SELECT ciphertext, nonce, tag FROM zernio_config WHERE key_name = ?',
                [$keyName]
            );
            if (!is_array($row) || ($row['ciphertext'] ?? null) === null) {
                return null;
            }
            $plain = ConfigCipher::decrypt((string)$row['ciphertext'], (string)$row['nonce'], (string)$row['tag']);
            if ($plain === null) {
                error_log('[config-cipher] undecryptable row for key ' . $keyName . ' (wrong master key or tampered data)');
            }
            return $plain;
        } catch (\Throwable $e) {
            error_log('[config-cipher] get failed for key ' . $keyName . ': ' . $e->getMessage());
            return null;
        }
    }
}

if (!function_exists('config_secret_set')) {
    function config_secret_set(string $keyName, string $plaintext): bool
    {
        try {
            if (!ConfigCipher::isConfigured() || !function_exists('db')) {
                error_log('[config-cipher] set refused for key ' . $keyName . ': no valid master key configured');
                return false;
            }
            $parts = ConfigCipher::encrypt($plaintext);
            $existing = db()->fetchOne('SELECT id FROM zernio_config WHERE key_name = ?', [$keyName]);
            if (is_array($existing) && isset($existing['id'])) {
                db()->update('zernio_config', $parts, 'id = ?', [(int)$existing['id']]);
            } else {
                db()->insert('zernio_config', ['key_name' => $keyName] + $parts);
            }
            return true;
        } catch (\Throwable $e) {
            error_log('[config-cipher] set failed for key ' . $keyName . ': ' . $e->getMessage());
            return false;
        }
    }
}
