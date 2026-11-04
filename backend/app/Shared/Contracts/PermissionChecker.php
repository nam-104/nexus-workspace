<?php

namespace App\Shared\Contracts;

/**
 * What a person may do in the current tenant. Implemented by the Authorization module.
 *
 * Runs inside a tenant context; without one nothing is allowed. A code that is not in the permission catalog is a
 * programming error and throws, so a typo in a route can never quietly deny (or allow) everyone.
 * Integration tokens never come here: they carry their own abilities.
 */
interface PermissionChecker
{
    public function allows(string $userId, string $permission): bool;

    /**
     * How far the permission reaches for this person, or null when they do not hold it. With several roles the
     * widest scope wins.
     */
    public function scope(string $userId, string $permission): ?DataScope;

    /**
     * Every permission the person holds, with its scope: what scope() answers for each code, in one go (for rules
     * that compare whole sets, such as "you may only hand out what you hold yourself").
     *
     * @return array<string, DataScope> permission code => scope
     */
    public function effective(string $userId): array;
}
