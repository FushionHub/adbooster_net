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
