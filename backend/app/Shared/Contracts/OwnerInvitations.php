<?php

namespace App\Shared\Contracts;

/**
 * Tells the first owner of a new workspace about it, by e-mail. Implemented by the Identity module (which owns accounts,
 * password links and mail). Call it after the workspace has been committed: the mail goes out after the response.
 */
interface OwnerInvitations
{
    /**
     * For an account made just now: a link to choose a password, valid for owner_invitation_hours.
     */
    public function inviteNewOwner(string $userId, string $email, string $workspaceName): void;

    /**
     * For an account that already existed: a notice only, with no link (the person signs in as before).
     */
    public function notifyExistingOwner(string $email, string $workspaceName): void;
}
