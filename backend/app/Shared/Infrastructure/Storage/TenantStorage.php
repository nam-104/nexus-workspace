<?php

namespace App\Shared\Infrastructure\Storage;

use App\Shared\MultiTenancy\Exceptions\TenantContextNotFoundException;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Contracts\Filesystem\Factory;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * The only way module code stores private files for a tenant.
 *
 * Everything lives under `tenants/{tenant_id}/`; the tenant comes from the running TenantContext, never from a
 * caller argument, and without a context every call throws. Paths are validated by StoragePath and, on a local disk,
 * the real location (after symbolic links) must still be inside the tenant's own folder.
 *
 * Temporary files live under `tenants/{tenant_id}/_tmp/` and have their own methods; the name `_tmp` is reserved
 * and cannot be used by the normal methods. Data that belongs to no tenant goes through GlobalStorage.
 */
final class TenantStorage
{
    private const TEMPORARY = '_tmp';

    public function __construct(
        private readonly Factory $disks,
        private readonly TenantContext $context,
    ) {}

    public function put(string $path, string $contents): void
    {
        $this->write($this->area().$this->normal($path), $contents);
    }

    public function get(string $path): ?string
    {
        $full = $this->area().$this->normal($path);
        $this->guardLocation($full);
        $contents = $this->disk()->get($full);

        return is_string($contents) ? $contents : null;
    }

    public function exists(string $path): bool
    {
        $full = $this->area().$this->normal($path);
        $this->guardLocation($full);

        return $this->disk()->exists($full);
    }

    public function delete(string $path): bool
    {
        $full = $this->area().$this->normal($path);
        $this->guardLocation($full);

        return $this->disk()->delete($full);
    }

    /**
     * Files under a directory of the tenant (recursively), as paths relative to the tenant's folder.
     *
     * @return list<string>
     */
    public function files(string $directory = ''): array
    {
        $directory = StoragePath::directory($directory);

        if ($directory === self::TEMPORARY || str_starts_with($directory, self::TEMPORARY.'/')) {
            throw new InvalidArgumentException('The _tmp folder is reserved for temporary files.');
        }

        $area = $this->area();
        $folder = rtrim($area.$directory, '/');
        $this->guardLocation($folder);

        return $this->relative($this->disk()->allFiles($folder), $area);
    }

    /**
     * Those of files($directory) not modified for at least $olderThanSeconds.
     *
     * @return list<string>
     */
    public function filesOlderThan(string $directory, int $olderThanSeconds): array
    {
        if ($olderThanSeconds < 0) {
            throw new InvalidArgumentException('The age must not be negative.');
        }

        $limit = time() - $olderThanSeconds;

        return array_values(array_filter($this->files($directory), fn (string $path): bool => $this->disk()->lastModified($this->area().$path) <= $limit));
    }

    public function putTemporary(string $path, string $contents): void
    {
        $this->write($this->area().self::TEMPORARY.'/'.StoragePath::file($path), $contents);
    }

    public function getTemporary(string $path): ?string
    {
        $full = $this->area().self::TEMPORARY.'/'.StoragePath::file($path);
        $this->guardLocation($full);
        $contents = $this->disk()->get($full);

        return is_string($contents) ? $contents : null;
    }

    /**
     * Deletes one temporary file of the tenant (an uploaded file that has been dealt with and must not stay on the disk).
     * True when it was there and is gone.
     */
    public function deleteTemporary(string $path): bool
    {
        $full = $this->area().self::TEMPORARY.'/'.StoragePath::file($path);
        $this->guardLocation($full);

        // The disk calls the deletion of a file that is not there a success; this says whether there was a file to delete.
        return $this->disk()->exists($full) && $this->disk()->delete($full);
    }

    /**
     * Deletes the tenant's temporary files not modified for at least $olderThanSeconds. Returns how many.
     */
    public function purgeTemporary(int $olderThanSeconds): int
    {
        if ($olderThanSeconds < 0) {
            throw new InvalidArgumentException('The age must not be negative.');
        }

        $folder = $this->area().self::TEMPORARY;
        $this->guardLocation($folder);
        $limit = time() - $olderThanSeconds;
        $deleted = 0;

        foreach ($this->disk()->allFiles($folder) as $file) {
            if ($this->disk()->lastModified($file) <= $limit && $this->disk()->delete($file)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    private function normal(string $path): string
    {
        $path = StoragePath::file($path);

        if ($path === self::TEMPORARY || str_starts_with($path, self::TEMPORARY.'/')) {
            throw new InvalidArgumentException('The _tmp folder is reserved for temporary files.');
        }

        return $path;
    }

    private function write(string $full, string $contents): void
    {
        $this->guardLocation($full);

        if (! $this->disk()->put($full, $contents)) {
            throw new RuntimeException('The file could not be written.');
        }
    }

    /**
     * On a local disk a symbolic link inside the tenant's folder could point at another tenant or outside the disk.
     * The closest existing ancestor of the target must resolve to a place inside the tenant's own folder.
     */
    private function guardLocation(string $full): void
    {
        if (! $this->isLocal()) {
            return;
        }

        $disk = $this->disk();
        $root = realpath($disk->path('tenants'));

        if ($root === false) {
            return; // nothing stored yet, so no link can exist
        }

        $area = $root.DIRECTORY_SEPARATOR.$this->tenantId();
        $candidate = $disk->path($full);

        while (! file_exists($candidate) && ! is_link($candidate)) {
            $parent = dirname($candidate);

            if ($parent === $candidate) {
                return;
            }

            $candidate = $parent;
        }

        $real = realpath($candidate);
        $inside = $real !== false && ($real === $area || str_starts_with($real, $area.DIRECTORY_SEPARATOR));

        // Until the tenant's folder exists the closest ancestor is the shared parent folder, which holds no links of its own.
        $notCreatedYet = $real === $root && ! file_exists($area);

        if (! $inside && ! $notCreatedYet) {
            throw new InvalidArgumentException('The path resolves outside the folder of the tenant.');
        }
    }

    /**
     * @param  array<array-key, string>  $paths
     * @return list<string>
     */
    private function relative(array $paths, string $area): array
    {
        $result = [];

        foreach ($paths as $path) {
            $relative = Str::after($path, $area);

            if (str_starts_with($relative, self::TEMPORARY.'/')) {
                continue;
            }

            $result[] = $relative;
        }

        sort($result);

        return $result;
    }

    private function area(): string
    {
        return 'tenants/'.$this->tenantId().'/';
    }

    private function diskName(): ?string
    {
        $name = config('tenancy.storage_disk');

        return is_string($name) && $name !== '' ? $name : null;
    }

    private function disk(): Filesystem
    {
        return $this->disks->disk($this->diskName());
    }

    /**
     * Only a local disk has real folders and links to check; other drivers (S3 and the like) have neither.
     */
    private function isLocal(): bool
    {
        return config('filesystems.disks.'.($this->diskName() ?? config('filesystems.default')).'.driver') === 'local';
    }

    private function tenantId(): string
    {
        $tenantId = $this->context->current() ?? throw new TenantContextNotFoundException('Tenant storage needs a tenant context.');

        // The id becomes a folder name; anything but a UUID could change which folder is addressed.
        if (! Str::isUuid($tenantId)) {
            throw new InvalidArgumentException('The tenant id of the context is not a UUID.');
        }

        return strtolower($tenantId);
    }
}
