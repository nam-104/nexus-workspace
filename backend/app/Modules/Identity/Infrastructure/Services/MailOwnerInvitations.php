<?php

namespace App\Modules\Identity\Infrastructure\Services;

use App\Shared\Contracts\OwnerInvitations;
use Illuminate\Support\Facades\Mail;

use function Illuminate\Support\defer;

/**
 * The mail to the first owner of a new workspace, sent after the response has gone. A new account gets the same kind of
 * link as a password reset (it is the same token store and the same endpoint), but valid for owner_invitation_hours:
 * the person may open the mail the next day.
 */
class MailOwnerInvitations implements OwnerInvitations
{
    public function __construct(private readonly PasswordResetTokens $tokens) {}

    public function inviteNewOwner(string $userId, string $email, string $workspaceName): void
    {
        $hours = max(1, (int) config('auth.password_reset.owner_invitation_hours'));
        $token = $this->tokens->issue($userId, $hours * 60);
        $link = rtrim((string) config('app.frontend_url'), '/').'/reset-password?'.http_build_query(['token' => $token, 'email' => $email]);

        defer(function () use ($email, $workspaceName, $hours, $link): void {
            Mail::raw(
                "You have been made the owner of the workspace {$workspaceName}.\n\nOpen this link within {$hours} hours to choose your password:\n{$link}\n\nIf you did not expect this, ignore this message: nobody can sign in to the account until a password is chosen.\n",
                fn ($message) => $message->to($email)->subject("You are the owner of {$workspaceName}"),
            );
        });
    }

    public function notifyExistingOwner(string $email, string $workspaceName): void
    {
        defer(function () use ($email, $workspaceName): void {
            Mail::raw(
                "You have been made an owner of the workspace {$workspaceName}.\n\nSign in as usual and choose it from your workspaces. If you did not expect this, contact the platform administrator.\n",
                fn ($message) => $message->to($email)->subject("You are an owner of {$workspaceName}"),
            );
        });
    }
}
