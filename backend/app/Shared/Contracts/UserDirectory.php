<?php

namespace App\Shared\Contracts;

/**
 * Looks up accounts of the Identity module for other modules, which may not read its tables or models.
 */
interface UserDirectory
{
    /**
     * The account with this email (case does not matter), or null.
     *
     * @return array{id: string, email: string, status: string}|null
     */
    public function findByEmail(string $email): ?array;
}
