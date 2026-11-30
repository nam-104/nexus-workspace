<?php

namespace App\Shared\Support\Normalizers;

/**
 * An email in the one form it is stored and compared in: trimmed, lower case.
 */
final class EmailNormalizer
{
    public static function normalize(string $email): string
    {
        return mb_strtolower(trim($email));
    }
}
