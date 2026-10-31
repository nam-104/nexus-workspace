<?php

namespace App\Shared\Infrastructure\Storage;

use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use RuntimeException;

/**
 * Files that belong to no tenant (platform assets, templates). They live under `shared/`, never under `tenants/`.
 * Separate from TenantStorage on purpose: tenant files must go through TenantStorage, and choosing this class by
 * mistake is visible in review and in the imports.
 */
final class GlobalStorage
{
    private const AREA = 'shared/';

    public function __construct(private readonly Factory $disks) {}

    public function put(string $path, string $contents): void
    {
        if (! $this->disk()->put(self::AREA.StoragePath::file($path), $contents)) {
            throw new RuntimeException('The file could not be written.');
        }
    }

    public function get(string $path): ?string
    {
        $contents = $this->disk()->get(self::AREA.StoragePath::file($path));

        return is_string($contents) ? $contents : null;
    }

    public function exists(string $path): bool
    {
        return $this->disk()->exists(self::AREA.StoragePath::file($path));
    }

    public function delete(string $path): bool
    {
        return $this->disk()->delete(self::AREA.StoragePath::file($path));
    }

    private function disk(): Filesystem
    {
        $name = config('tenancy.storage_disk');

        return $this->disks->disk(is_string($name) && $name !== '' ? $name : null);
    }
}
