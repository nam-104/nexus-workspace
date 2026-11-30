<?php

namespace App\Shared\Security\Encryption;

use App\Shared\Security\KeySet;

/**
 * Encrypts confidential columns (docs/security/security-policy.md, mục 4) with XChaCha20-Poly1305 and the data keys
 * of config/security.php, never APP_KEY. A payload reads "v<version>:<base64(nonce || ciphertext)>": the version picks
 * the key, so a key can be replaced without losing what the old one wrote. The purpose (a label such as
 * "employees.salary") is bound in as associated data: a payload copied into another column does not decrypt.
 */
final class DataKeyring
{
    private readonly KeySet $keys;

    /**
     * @param  array<int, string>  $keys  version => 32 raw bytes
     */
    public function __construct(array $keys, int $current)
    {
        $this->keys = new KeySet($keys, $current);
    }

    public static function fromConfig(): self
    {
        $set = KeySet::fromConfig('security.encryption');
        $keys = [];
        foreach ($set->versions() as $version) {
            $keys[$version] = $set->key($version);
        }

        return new self($keys, $set->current());
    }

    public function encrypt(string $plain, string $purpose): string
    {
        $version = $this->keys->current();
        $nonce = random_bytes(SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES);
        $cipher = sodium_crypto_aead_xchacha20poly1305_ietf_encrypt($plain, $purpose, $nonce, $this->keys->key($version));

        return 'v'.$version.':'.base64_encode($nonce.$cipher);
    }

    public function decrypt(string $payload, string $purpose): string
    {
        if (preg_match('/^v([1-9][0-9]*):(.+)$/s', $payload, $match) !== 1) {
            throw new EncryptionException('The payload does not carry a key version.');
        }

        $raw = base64_decode($match[2], true);
        $nonceBytes = SODIUM_CRYPTO_AEAD_XCHACHA20POLY1305_IETF_NPUBBYTES;
        if ($raw === false || strlen($raw) <= $nonceBytes) {
            throw new EncryptionException('The payload is not a valid ciphertext.');
        }

        $plain = sodium_crypto_aead_xchacha20poly1305_ietf_decrypt(
            substr($raw, $nonceBytes),
            $purpose,
            substr($raw, 0, $nonceBytes),
            $this->keys->key((int) $match[1]),
        );

        return $plain === false ? throw new EncryptionException('The payload could not be decrypted.') : $plain;
    }
}
