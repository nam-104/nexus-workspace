<?php

namespace App\Modules\Work\Domain;

/**
 * The name a file is shown and downloaded under. It is only ever text: the file is stored under a name of its own.
 */
final class AttachmentName
{
    private const MAX_LENGTH = 255;

    /**
     * Without control and invisible characters (the ones that reverse the reading order among them), without the
     * characters a file system reads as something else, without dots or spaces at either end, at most 255 characters with
     * the extension kept. May be empty.
     */
    public static function clean(string $name): string
    {
        $name = (string) preg_replace('/\p{C}+/u', '', mb_scrub($name, 'UTF-8'));
        $name = trim((string) preg_replace('~[\\\\/:*?"<>|]~u', '_', $name), ' .');

        if (mb_strlen($name) <= self::MAX_LENGTH) {
            return $name;
        }

        $dot = mb_strrpos($name, '.');
        $end = $dot === false ? '' : mb_substr($name, $dot);
        $end = mb_strlen($end) < 20 ? $end : '';

        return mb_substr($name, 0, self::MAX_LENGTH - mb_strlen($end)).$end;
    }
}
