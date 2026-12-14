<?php

namespace App\Modules\Tenant\Infrastructure\Jobs;

use App\Modules\Tenant\Infrastructure\Persistence\Models\Invitation;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Shared\Infrastructure\Queue\TenantScopedJob;
use App\Shared\Security\Token;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use SensitiveParameter;

/**
 * The mail that carries an invitation link to the person invited, sent by the queue worker inside the tenant that was
 * current when the invitation was made (the queue hook writes it into the payload; this class never names a tenant).
 *
 * The token is the key to the invitation, so it is kept out of everything that is read by people: the payload is
 * encrypted (ShouldBeEncrypted), the constructor argument is hidden from stack traces, and the mail is the only place it
 * is written in clear text. The job runs after the invitation's transaction committed; if the invitation was withdrawn,
 * accepted or sent again in the meantime, the token no longer opens it and nothing is sent.
 */
final class SendInvitationMail implements ShouldBeEncrypted, ShouldQueue, TenantScopedJob
{
    use Dispatchable, Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 300];

    public function __construct(private readonly string $invitationId, #[SensitiveParameter] private readonly string $token)
    {
        $this->afterCommit();
    }

    public function handle(): void
    {
        $invitation = Invitation::query()->find($this->invitationId);

        if ($invitation === null || $invitation->statusAt(now()) !== 'open' || ! Token::equals(Token::hash($this->token), $invitation->token_hash)) {
            return;
        }

        $workspace = Tenant::query()->findOrFail($invitation->tenant_id)->name;
        $link = rtrim((string) config('app.frontend_url'), '/').'/accept-invitation?'.http_build_query(['token' => $this->token]);
        $until = $invitation->expires_at->copy()->utc()->format('Y-m-d H:i').' UTC';

        Mail::raw(
            "You have been invited to the workspace {$workspace}.\n\nOpen this link to accept the invitation (it works until {$until}):\n{$link}\n\nIf you did not expect this, ignore this message: nothing changes until the link is opened.\n",
            fn ($message) => $message->to($invitation->email)->subject("You are invited to {$workspace}"),
        );
    }
}
