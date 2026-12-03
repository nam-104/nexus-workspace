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

    /**
     * The account with this id, or null.
     *
     * @return array{id: string, email: string, status: string}|null
     */
    public function findById(string $id): ?array;

    /**
     * Whether the person chose a password: false for an account made for an invitation until they do. An unknown id is false.
     */
    public function hasChosenPassword(string $id): bool;

    /**
     * Sets the first password of an account that has none, and only of such an account: the write names the condition, so
     * a password somebody chose is never replaced, not even by two requests that race. True when it was set, false when the
     * account has a password already (or is unknown).
     */
    public function chooseInitialPassword(string $id, string $password): bool;
}
