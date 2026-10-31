<?php

namespace Tests\Support;

use FilesystemIterator;
use Illuminate\Support\Facades\File;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * A local disk in a throw-away folder for storage tests, plus the link helpers they need.
 */
final class ThrowawayDisk
{
    private static string $root = '';

    public static function create(): string
    {
        $root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nexus-storage-'.bin2hex(random_bytes(6));
        mkdir($root);
        self::$root = $root;

        config(['filesystems.disks.tenant_test' => ['driver' => 'local', 'root' => $root], 'tenancy.storage_disk' => 'tenant_test']);
        app('filesystem')->forgetDisk('tenant_test');

        return $root;
    }

    public static function destroy(): void
    {
        // Remove links first so deleting the folder can never follow one out of the throw-away root.
        foreach (glob(self::$root.DIRECTORY_SEPARATOR.'tenants'.DIRECTORY_SEPARATOR.'*'.DIRECTORY_SEPARATOR.'*') ?: [] as $entry) {
            if (self::isLink($entry)) {
                self::removeLink($entry);
            }
        }

        File::deleteDirectory(self::$root);
    }

    /** Absolute path of a file on the throw-away disk. */
    public static function path(string $relative): string
    {
        return self::$root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative);
    }

    /**
     * Every path (files and folders) under the disk root, relative and sorted.
     *
     * @return list<string>
     */
    public static function tree(): array
    {
        $paths = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::$root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);

        foreach ($iterator as $item) {
            $paths[] = str_replace(DIRECTORY_SEPARATOR, '/', substr($item->getPathname(), strlen(self::$root) + 1));
        }
        sort($paths);

        return $paths;
    }

    /** A link, or on Windows a junction: the real location differs from the path that was asked for. */
    public static function isLink(string $path): bool
    {
        if (is_link($path)) {
            return true;
        }

        $real = realpath($path);

        return $real !== false && strcasecmp(str_replace('/', DIRECTORY_SEPARATOR, $real), str_replace('/', DIRECTORY_SEPARATOR, $path)) !== 0;
    }

    /** Removes a link without touching what it points at. */
    public static function removeLink(string $link): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            exec('cmd /c rmdir '.escapeshellarg($link).' 2>&1');

            return;
        }

        unlink($link);
    }

    /**
     * Makes $link a directory link to $target: a symbolic link, or on Windows without the privilege a junction
     * (a link to a folder that resolves the same way for the code under test). Returns false when neither is possible.
     */
    public static function link(string $target, string $link): bool
    {
        if (@symlink($target, $link)) {
            return true;
        }

        if (PHP_OS_FAMILY === 'Windows') {
            exec('cmd /c mklink /J '.escapeshellarg($link).' '.escapeshellarg($target).' 2>&1', $output, $code);

            return $code === 0;
        }

        return false;
    }
}
