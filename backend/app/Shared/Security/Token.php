<?php

namespace App\Shared\Security;

/**
 * A secret that is mailed to a person and later shown back to prove they got the mail (an invitation link).
 *
 * The secret is 32 bytes from the operating system's random source, written as 64 lower-case hex characters. It exists in
 * clear text only in the mail and in the request that uses it; the database keeps its SHA-256, so a copy of the table is
 * of no use. A SHA-256 of a random 256-bit value cannot be walked back, and cannot be guessed, so no salt or slow hash is
 * needed (a password would need one, a token does not).
 */
final class Token
{
    /** Length in hex characters of a token and of its hash. */
    public const LENGTH = 64;

    /**
     * A new token and its hash. Keep the hash; send the token.
     *
     * @return array{plain: string, hash: string}
     */
    public static function make(): array
    {
        $plain = bin2hex(random_bytes(self::LENGTH / 2));

        return ['plain' => $plain, 'hash' => self::hash($plain)];
    }

    /** The hash that is kept for a token. */
    public static function hash(string $plain): string
    {
        return hash('sha256', $plain);
    }

    /**
     * Whether a string has the shape of a token (or of a hash: they look the same), so that nothing else, a newline
     * after it included, is ever looked up.
     */
    public static function isWellFormed(string $value): bool
    {
        return preg_match('/\A[0-9a-f]{'.self::LENGTH.'}\z/', $value) === 1;
    }

    /** Compares two hashes in time that does not depend on where they differ. */
    public static function equals(string $known, string $given): bool
    {
        return hash_equals($known, $given);
    }
}
