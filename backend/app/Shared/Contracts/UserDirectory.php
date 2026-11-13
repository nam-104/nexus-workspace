<?php

namespace App\Shared\Contracts;

/**
 * Looks up and registers accounts of the Identity module for other modules, which may not read its tables or models.
 */
interface UserDirectory
{
    /**
     * The account with this email (case does not matter), or null.
     *
     * @return array{id: string, email: string, status: string}|null
     */
    public function findByEmail(string $email): ?array;

    /**
     * Registers an active account that nobody can sign in to yet: its password is random and unknown, so the person
     * has to choose one through a link (OwnerInvitations). Runs inside the caller's transaction.
     *
     * @return array{id: string, email: string, status: string}
     */
    public function register(string $email, string $fullName): array;
}
