<?php

namespace App\Modules\HRM\Domain;

/**
 * A national id in the one form it is stored, indexed and searched in (docs/plan/p2-03-employees-ke-hoach.md, 4.3):
 * spaces, dots and dashes dropped, then exactly 9 digits (CMND) or 12 digits (CCCD). Anything else is not an id.
 */
final class NationalIdNormalizer
{
    public static function normalize(string $raw): ?string
    {
        $digits = str_replace([' ', '.', '-'], '', trim($raw));

        return preg_match('/^(?:[0-9]{9}|[0-9]{12})$/D', $digits) === 1 ? $digits : null;
    }
}
