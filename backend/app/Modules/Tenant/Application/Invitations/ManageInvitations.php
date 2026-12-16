<?php

namespace App\Modules\Tenant\Application\Invitations;

use App\Modules\Tenant\Infrastructure\Persistence\Models\Invitation;
use App\Modules\Tenant\Infrastructure\Persistence\Models\InvitationRole;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Contracts\RoleAssignmentGuard;
use App\Shared\Contracts\UserDirectory;
use App\Shared\Exceptions\BusinessException;
use App\Shared\MultiTenancy\TenantContext;
use App\Shared\Security\Token;
use App\Shared\Support\Normalizers\EmailNormalizer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Inviting people to the current workspace, and renewing and withdrawing what was sent. Runs inside the tenant context;
 * the route checks member.invite.
 *
 * - An invitation belongs to a membership that is INVITED. A person with no account gets one made for the invitation
 *   (nobody knows its password until they choose one); the full name is used then and ignored otherwise, so the answer
 *   never tells whether an address already had an account.
 * - Roles named in the invitation need role.assign as well and pass the rules of the role screens for the person who
 *   invites. They are stored with the invitation and given when it is accepted, so withdrawing it leaves nothing behind.
 * - With $linkEmployeeByEmail the invitation asks to be linked, when it is accepted, to the employee who has the same
 *   email (P2-06; see AcceptInvitation). Asking needs member.update and employee.view besides member.invite.
 * - A workspace has at most invitations.max_open open invitations; one that has expired no longer counts, and a person
 *   whose invitation lapsed can be invited again: the lapsed one is replaced.
 * - Making, renewing and counting take the workspace's invitation lock, so two requests cannot together pass the limit.
 */
final class ManageInvitations
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly UserDirectory $users,
        private readonly RoleAssignmentGuard $roles,
        private readonly PermissionChecker $permissions,
        private readonly InvitationNotifier $notifier,
        private readonly TenantContext $context,
    ) {}

    /**
     * @param  list<string>  $roleIds  roles the person gets when they accept
     * @param  bool  $linkEmployeeByEmail  link the person to the employee with their email when they accept
     *
     * @throws BusinessException already_member (409), invitation_exists (409), invitation_limit_reached (409), invitation_not_possible (422), and the rules of the role screens (403, 422)
     * @throws AuthorizationException when roles are named and the person who invites does not hold role.assign, or the link is asked and they hold neither member.update nor employee.view
     * @throws ValidationException when a role is not one of this workspace
     */
    public function invite(string $actorId, string $email, string $fullName, array $roleIds, bool $linkEmployeeByEmail = false): Invitation
    {
        $email = EmailNormalizer::normalize($email);
        $roleIds = array_values(array_unique($roleIds));

        if ($linkEmployeeByEmail && ! ($this->permissions->allows($actorId, 'member.update') && $this->permissions->allows($actorId, 'employee.view'))) {
            throw new AuthorizationException;
        }

        if ($roleIds !== []) {
            if (! $this->permissions->allows($actorId, 'role.assign')) {
                throw new AuthorizationException;
            }
            $unknown = $this->roles->unknownIds($roleIds);
            if ($unknown !== []) {
                throw ValidationException::withMessages(['role_ids' => 'These roles do not exist in this workspace: '.implode(', ', $unknown).'.']);
            }
            $this->roles->assertMayAssign($roleIds, $actorId);
        }

        $sent = null;
        $invitation = DB::transaction(function () use ($actorId, $email, $fullName, $roleIds, $linkEmployeeByEmail, &$sent): Invitation {
            $this->lock();
            $now = now();

            $account = $this->users->findByEmail($email);
            if ($account !== null && $account['status'] !== 'ACTIVE') {
                throw new BusinessException('invitation_not_possible', 'This address cannot be invited.', 422);
            }

            $member = $account === null ? null : TenantUser::query()->where('user_id', $account['id'])->first();
            if ($member !== null && $member->status !== 'INVITED') {
                throw new BusinessException('already_member', 'This person is already a member of the workspace.', 409);
            }

            if ($member !== null) {
                $this->replaceLapsedOrRefuse($member, $now);
            }
            $this->assertRoom($now);

            $account ??= $this->users->register($email, $fullName);
            if ($member === null) {
                $member = new TenantUser(['user_id' => $account['id']]);
                $member->status = 'INVITED';
                $member->save();
            }

            $token = Token::make();
            $invitation = new Invitation;
            $invitation->forceFill([
                'tenant_user_id' => $member->id,
                'email' => $email,
                'token_hash' => $token['hash'],
                'expires_at' => $this->expiry($now),
                'invited_by_user_id' => $actorId,
                'link_employee_by_email' => $linkEmployeeByEmail,
            ])->save();

            foreach ($roleIds as $roleId) {
                InvitationRole::query()->create(['invitation_id' => $invitation->id, 'role_id' => $roleId]);
            }

            $this->audit->record('invitation.created', 'invitation', $invitation->id, newValues: [
                'email' => $email, 'role_ids' => $roleIds, 'expires_at' => $invitation->expires_at->toIso8601String(),
                'link_employee_by_email' => $linkEmployeeByEmail,
            ]);
            $sent = $token['plain'];

            return $invitation;
        });

        $this->notifyAfterCommit($invitation, (string) $sent);

        return $invitation->load('roles');
    }

    /**
     * A new token and a new expiry for an invitation that is still open or has lapsed: the earlier link stops working.
     *
     * @throws BusinessException invitation_not_open (409), invitation_limit_reached (409)
     */
    public function resend(string $actorId, Invitation $invitation): Invitation
    {
        $sent = null;
        $renewed = DB::transaction(function () use ($invitation, &$sent): Invitation {
            $this->lock();
            $now = now();

            $current = $this->lockedOpen($invitation, $now);
            // A lapsed invitation is open again, so it takes a place like any other.
            if ($current->statusAt($now) === 'expired') {
                $this->assertRoom($now);
            }

            $token = Token::make();
            $old = $current->expires_at;
            $current->forceFill(['token_hash' => $token['hash'], 'expires_at' => $this->expiry($now)])->save();

            $this->audit->record('invitation.resent', 'invitation', $current->id, ['expires_at' => $old->toIso8601String()], ['expires_at' => $current->expires_at->toIso8601String()]);
            $sent = $token['plain'];

            return $current;
        });

        $this->notifyAfterCommit($renewed, (string) $sent);

        return $renewed->load('roles');
    }

    /**
     * Withdraws an invitation that is open or has lapsed, and the membership that was waiting for it. The account made for
     * it stays: it belongs to the person, not to the workspace.
     *
     * @throws BusinessException invitation_not_open (409)
     */
    public function revoke(string $actorId, Invitation $invitation): void
    {
        DB::transaction(function () use ($invitation): void {
            $this->lock();
            $now = now();

            $current = $this->lockedOpen($invitation, $now);
            $current->forceFill(['revoked_at' => $now])->save();
            TenantUser::query()->whereKey($current->tenant_user_id)->where('status', 'INVITED')->first()?->delete();

            $this->audit->record('invitation.revoked', 'invitation', $current->id, ['email' => $current->email]);
        });
    }

    /** The invitation read again under the lock; accepted or revoked meanwhile (or before) is refused. */
    private function lockedOpen(Invitation $invitation, Carbon $now): Invitation
    {
        $current = Invitation::query()->whereKey($invitation->id)->lockForUpdate()->firstOrFail();

        if (! in_array($current->statusAt($now), ['open', 'expired'], true)) {
            throw new BusinessException('invitation_not_open', 'This invitation was already accepted or withdrawn.', 409);
        }

        return $current;
    }

    /**
     * The person was invited before and is still waiting. An invitation that can still be accepted is a reason to send it
     * again, not to make another; one that lapsed is withdrawn here so a new one can take its place.
     */
    private function replaceLapsedOrRefuse(TenantUser $member, Carbon $now): void
    {
        $open = Invitation::query()->where('tenant_user_id', $member->id)->whereNull('accepted_at')->whereNull('revoked_at')->first();
        if ($open === null) {
            return;
        }

        if ($open->expires_at->greaterThan($now)) {
            throw new BusinessException('invitation_exists', 'This person already has an open invitation. Send it again instead.', 409);
        }

        $open->forceFill(['revoked_at' => $now])->save();
        $this->audit->record('invitation.replaced', 'invitation', $open->id, ['email' => $open->email, 'expired_at' => $open->expires_at->toIso8601String()]);
    }

    /** Invitations that can still be accepted count; those that lapsed do not. */
    private function assertRoom(Carbon $now): void
    {
        $open = Invitation::query()->whereNull('accepted_at')->whereNull('revoked_at')->where('expires_at', '>', $now)->count();

        if ($open >= (int) config('invitations.max_open')) {
            throw new BusinessException('invitation_limit_reached', 'The workspace has as many open invitations as it may have. Withdraw some, or wait for them to lapse.', 409);
        }
    }

    private function expiry(Carbon $now): Carbon
    {
        return $now->copy()->addDays((int) config('invitations.expire_days'));
    }

    /** One change at a time per workspace, so the limit holds when two invitations are made together. */
    private function lock(): void
    {
        DB::statement('SELECT pg_advisory_xact_lock(hashtext(?))', ['invitations:'.$this->context->current()]);
    }

    private function notifyAfterCommit(Invitation $invitation, string $token): void
    {
        DB::afterCommit(fn () => $this->notifier->send($invitation, $token));
    }
}
