<?php

namespace App\Shared\Security;

use App\Shared\Security\Encryption\EncryptionException;

/**
 * The versioned keys of one purpose (data encryption, blind index): version => 32 raw bytes, and the version that
 * writes. Old versions stay so that what they wrote can still be read; the config names them, the code never guesses.
 */
final class KeySet
{
    public const KEY_BYTES = 32;

    /**
     * @param  array<int, string>  $keys  version => 32 raw bytes
     */
    public function __construct(private readonly array $keys, private readonly int $current)
    {
        foreach ($keys as $version => $key) {
            if ($version < 1 || strlen($key) !== self::KEY_BYTES) {
                throw new EncryptionException("Key version [{$version}] must be a positive version holding ".self::KEY_BYTES.' bytes.');
            }
        }

        if (! array_key_exists($current, $keys)) {
            throw new EncryptionException("The current key version [{$current}] has no key configured.");
        }
    }

    /**
     * Reads one config entry shaped ['current' => int, 'versions' => [version => base64 of 32 bytes]].
     */
    public static function fromConfig(string $path): self
    {
        $config = config($path);
        $keys = [];

        foreach (is_array($config['versions'] ?? null) ? $config['versions'] : [] as $version => $encoded) {
            $raw = is_string($encoded) ? base64_decode($encoded, true) : false;
            if ($raw === false) {
                throw new EncryptionException("Key version [{$version}] in [{$path}] is not valid base64.");
            }
            $keys[(int) $version] = $raw;
        }

        return new self($keys, (int) ($config['current'] ?? 0));
    }

    public function current(): int
    {
        return $this->current;
    }

    public function key(int $version): string
    {
        return $this->keys[$version] ?? throw new EncryptionException("No key for version [{$version}].");
    }

    /**
     * @return list<int> the current version first, then the others from the newest
     */
    public function versions(): array
    {
        $others = array_keys($this->keys);
        rsort($others);

        return array_values(array_unique([$this->current, ...$others]));
    }
}
