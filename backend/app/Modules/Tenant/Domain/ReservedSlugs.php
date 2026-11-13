<?php

namespace App\Modules\Tenant\Domain;

/**
 * What a workspace slug may look like, and the names no workspace may take: they are, or may one day be, addresses or
 * routes of the platform itself.
 */
final class ReservedSlugs
{
    /** 3 to 40 lowercase letters, digits and single hyphens; no hyphen at either end and none next to another. */
    public const string PATTERN = '/^[a-z0-9](?:[a-z0-9]|-(?!-)){1,38}[a-z0-9]$/';

    private const array RESERVED = [
        'admin', 'api', 'app', 'assets', 'auth', 'billing', 'blog', 'cdn', 'dashboard', 'docs', 'health', 'help',
        'internal', 'login', 'mail', 'nexus', 'platform', 'register', 'root', 'signup', 'smtp', 'static', 'status',
        'support', 'system', 'test', 'webhooks', 'www',
    ];

    public static function isReserved(string $slug): bool
    {
        return in_array($slug, self::RESERVED, true);
    }
}
