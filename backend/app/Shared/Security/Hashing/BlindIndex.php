<?php

namespace App\Shared\Security\Hashing;

use App\Shared\Security\KeySet;

/**
 * Finds an encrypted column by exact value: HMAC-SHA256 of the normalized value under a key of its own (not the data
 * key). The workspace and a label of the column go into the input, so the same value gives another index in another
 * workspace (whoever reads the database cannot tell that one person works in two) and in another column. Every part
 * is written with its length in front, so where one ends and the next begins cannot be shifted. The index reads
 * "v<version>:<hex>"; while a key is being replaced, a search tries the index of every version.
 */
final class BlindIndex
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
        $set = KeySet::fromConfig('security.blind_index');
        $keys = [];
        foreach ($set->versions() as $version) {
            $keys[$version] = $set->key($version);
        }

        return new self($keys, $set->current());
    }

    public function compute(string $label, string $tenantId, string $normalized): string
    {
        return $this->forVersion($this->keys->current(), $label, $tenantId, $normalized);
    }

    /**
     * @return list<string> the index under every configured key version, the current one first
     */
    public function candidates(string $label, string $tenantId, string $normalized): array
    {
        return array_map(fn (int $version): string => $this->forVersion($version, $label, $tenantId, $normalized), $this->keys->versions());
    }

    private function forVersion(int $version, string $label, string $tenantId, string $normalized): string
    {
        $input = '';
        foreach (['nexus:blind:'.$label, $tenantId, $normalized] as $part) {
            $input .= pack('N', strlen($part)).$part;
        }

        return 'v'.$version.':'.hash_hmac('sha256', $input, $this->keys->key($version));
    }
}
