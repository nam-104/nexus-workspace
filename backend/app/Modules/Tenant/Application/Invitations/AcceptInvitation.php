<?php

namespace App\Modules\Tenant\Application\Invitations;

use App\Modules\Tenant\Infrastructure\Persistence\Models\Invitation;
use App\Modules\Tenant\Infrastructure\Persistence\Models\InvitationRole;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Tenant;
use App\Modules\Tenant\Infrastructure\Persistence\Models\TenantUser;
use App\Shared\Contracts\AuditLogger;
use App\Shared\Contracts\DataScopeFilter;
use App\Shared\Contracts\EmployeeAccountLink;
use App\Shared\Contracts\EmployeeLinkTarget;
use App\Shared\Contracts\PermissionChecker;
use App\Shared\Contracts\RoleAssignmentGuard;
use App\Shared\Contracts\UserDirectory;
use App\Shared\Exceptions\BusinessException;
use App\Shared\MultiTenancy\TenantContext;
use App\Shared\Security\Token;
use Closure;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Looking at an invitation and accepting it, with nothing but its token: no sign-in, no workspace chosen.
 *
 * The invitation is found by the SHA-256 of the token through find_invitation_by_token (the only way to reach a row before
 * a workspace is chosen), and everything after that runs inside the workspace the invitation belongs to, under its
 * row-level security. A token that is malformed, unknown, expired, used or withdrawn gets the same 404, so the answer
 * says nothing about which of these it was; the name of the workspace is told only to the person who accepted.
 *
 * - The account made for an invitation has no password until its person chooses one, here. The choice is written with the
 *   condition "no password yet", so a password somebody chose is never replaced, by this or by two requests that race.
 *   An account that has one must not send another (422), and one that has none must send one (422).
 * - Somebody who is signed in must be the person invited (422 otherwise): the invitation is for one account.
 * - The roles of the invitation are given here, asked again of the person who invited, because time has passed.
 * - An invitation that asked for it links the person to the employee with the same email (P2-06). That is also asked
 *   again of the person who invited: they must still hold member.update, and employee.view over that employee. Whatever is
 *   not so (no such employee, one who left, one already linked, the inviter lost a right) leaves the person unlinked and the
 *   invitation accepted, with the reason in the audit log (invitation.employee_link_skipped).
 */
final class AcceptInvitation
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly UserDirectory $users,
        private readonly RoleAssignmentGuard $roles,
        private readonly AuditLogger $audit,
        private readonly EmployeeAccountLink $employees,
        private readonly DataScopeFilter $scope,
        private readonly PermissionChecker $permissions,
    ) {}

    /**
     * What a screen needs to ask the right thing of the person: whether they have to choose a password, and until when.
     *
     * @return array{needs_password: bool, expires_at: string}
     *
     * @throws ModelNotFoundException for any token that does not open an invitation
     */
    public function inspect(string $token): array
    {
        return $this->inside($token, false, function (Invitation $invitation): array {
            $member = $this->waitingMember($invitation);

            return [
                'needs_password' => ! $this->users->hasChosenPassword($member->user_id),
                'expires_at' => $invitation->expires_at->toIso8601String(),
            ];
        });
    }

    /**
     * @param  string|null  $callerId  the account that is signed in, if any
     *
     * @throws ModelNotFoundException for any token that does not open an invitation
     * @throws BusinessException invitation_wrong_account, invitation_password_not_needed, invitation_not_possible (all 422)
     * @throws ValidationException when the account has no password yet and none was sent
     */
    public function accept(string $token, ?string $password, ?string $callerId): AcceptedInvitation
    {
        return $this->inside($token, true, function (Invitation $invitation) use ($password, $callerId): AcceptedInvitation {
            $member = $this->waitingMember($invitation);

            $account = $this->users->findById($member->user_id);
            if ($account === null || $account['status'] !== 'ACTIVE') {
                throw new BusinessException('invitation_not_possible', 'This invitation cannot be accepted.', 422);
            }
            if ($callerId !== null && $callerId !== $account['id']) {
                throw new BusinessException('invitation_wrong_account', 'You are signed in as someone else. Sign out, or sign in as the person who was invited.', 422);
            }

            $this->settlePassword($account['id'], $password);

            $member->status = 'ACTIVE';
            $member->save();
            $invitation->forceFill(['accepted_at' => now()])->save();

            $wanted = array_values($invitation->roles->map(fn (InvitationRole $role) => $role->role_id)->sort()->all());
            $roles = $this->roles->giveInvited($account['id'], $wanted, $invitation->invited_by_user_id);

            $this->audit->record('invitation.accepted', 'invitation', $invitation->id, newValues: [
                'user_id' => $account['id'], 'email' => $invitation->email, 'role_ids' => $roles['given'],
            ]);
            if ($roles['skipped'] !== []) {
                $this->audit->record('invitation.roles_skipped', 'invitation', $invitation->id, newValues: [
                    'user_id' => $account['id'], 'skipped' => $roles['skipped'],
                ]);
            }

            if ($invitation->link_employee_by_email) {
                $this->linkEmployeeByEmail($invitation, $member);
            }

            $workspace = Tenant::query()->findOrFail($invitation->tenant_id);

            return new AcceptedInvitation($workspace->id, $workspace->name, $workspace->slug);
        });
    }

    /**
     * Resolves the token and runs the callback inside the workspace of the invitation, with the invitation that is still
     * open, read again under its lock when the callback changes it.
     *
     * @template T
     *
     * @param  Closure(Invitation): T  $callback
     * @return T
     */
    private function inside(string $token, bool $lock, Closure $callback): mixed
    {
        if (! Token::isWellFormed($token)) {
            self::notFound();
        }

        $found = DB::selectOne('select * from find_invitation_by_token(?)', [Token::hash($token)]);
        if ($found === null) {
            self::notFound();
        }

        return $this->context->run((string) $found->tenant_id, function () use ($found, $lock, $callback) {
            $query = Invitation::query()->with('roles')->whereKey($found->id);
            if ($lock) {
                $query->lockForUpdate();
            }

            $invitation = $query->first();
            if ($invitation === null || $invitation->statusAt(now()) !== 'open') {
                self::notFound();
            }

            return $callback($invitation);
        });
    }

    /**
     * Links the member that has just accepted to the employee with the email of the invitation, or says why not. The member
     * row was written first and the employee row is locked now: the same order as ManageMemberEmployeeLink.
     */
    private function linkEmployeeByEmail(Invitation $invitation, TenantUser $member): void
    {
        $found = $this->employeeToLink($invitation);

        if (is_string($found)) {
            $this->audit->record('invitation.employee_link_skipped', 'invitation', $invitation->id, newValues: [
                'user_id' => $member->user_id, 'reason' => $found,
            ]);

            return;
        }

        $member->forceFill(['employee_id' => $found->id])->save();
        $this->employees->assignUser($found->id, $member->user_id);

        $this->audit->record('member.employee_linked', 'member', $member->id, newValues: [
            'user_id' => $member->user_id, 'employee_id' => $found->id, 'source' => 'invitation', 'invitation_id' => $invitation->id,
        ]);
    }

    /** The employee to link (locked), or the reason there is none to link. */
    private function employeeToLink(Invitation $invitation): EmployeeLinkTarget|string
    {
        $inviter = $invitation->invited_by_user_id;
        if ($inviter === null || ! $this->permissions->allows($inviter, 'member.update')) {
            return 'inviter_cannot_link';
        }

        $target = $this->employees->lockMatchingEmail($invitation->email);

        return match (true) {
            $target === null => 'no_matching_employee',
            $target->isTerminated() => 'employee_terminated',
            $target->userId !== null => 'employee_already_linked',
            ! $this->scope->coversForUser($inviter, 'employee.view', $target) => 'inviter_cannot_reach_employee',
            default => $target,
        };
    }

    /** The membership the invitation is for, which must still be waiting. */
    private function waitingMember(Invitation $invitation): TenantUser
    {
        $member = TenantUser::query()->whereKey($invitation->tenant_user_id)->first();

        if ($member === null || $member->status !== 'INVITED') {
            self::notFound();
        }

        return $member;
    }

    /**
     * An account with no password must choose one; one that has a password must not send another.
     */
    private function settlePassword(string $userId, ?string $password): void
    {
        if ($this->users->hasChosenPassword($userId)) {
            if ($password !== null) {
                throw new BusinessException('invitation_password_not_needed', 'This account already has a password: accept the invitation without one.', 422);
            }

            return;
        }

        if ($password === null) {
            throw ValidationException::withMessages(['password' => 'Choose a password to accept this invitation.']);
        }

        // False when the account got a password between the question and the write: the choice is not ours to overwrite.
        if (! $this->users->chooseInitialPassword($userId, $password)) {
            throw new BusinessException('invitation_password_not_needed', 'This account already has a password: accept the invitation without one.', 422);
        }
    }

    /** Every wrong token ends here, so every wrong token gets the same answer. */
    private static function notFound(): never
    {
        throw (new ModelNotFoundException)->setModel(Invitation::class);
    }
}
