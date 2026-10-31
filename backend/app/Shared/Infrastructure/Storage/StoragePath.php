<?php

namespace App\Shared\Infrastructure\Storage;

use InvalidArgumentException;

/**
 * Validation of the relative paths that module code passes to TenantStorage and GlobalStorage.
 *
 * A path is a list of segments separated by "/", each made of letters, digits and . _ - only, and never "." or "..".
 * That leaves nothing to interpret: no absolute paths, drive letters, backslashes, percent-encoding, NUL bytes or
 * empty segments, so a path cannot leave the folder it is placed in.
 */
final class StoragePath
{
    private const SEGMENT_PATTERN = '/^[A-Za-z0-9._-]{1,128}$/';

    private const MAX_LENGTH = 512;

    /**
     * @return non-empty-string
     */
    public static function file(string $path): string
    {
        $path = self::normalized($path);

        if ($path === '') {
            throw new InvalidArgumentException('A storage path must not be empty.');
        }

        return $path;
    }

    /**
     * A directory path; the empty string means the root of the area.
     */
    public static function directory(string $path): string
    {
        return self::normalized($path);
    }

    private static function normalized(string $path): string
    {
        if ($path === '') {
            return '';
        }

        if (strlen($path) > self::MAX_LENGTH) {
            throw new InvalidArgumentException('A storage path is limited to '.self::MAX_LENGTH.' characters.');
        }

        foreach (explode('/', $path) as $segment) {
            if ($segment === '.' || $segment === '..' || preg_match(self::SEGMENT_PATTERN, $segment) !== 1) {
                throw new InvalidArgumentException('A storage path may only contain segments of letters, digits and . _ -');
            }
        }

        return $path;
    }
}
