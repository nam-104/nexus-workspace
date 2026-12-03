<?php

use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Tenant\Application\Invitations\InvitationNotifier;
use App\Modules\Tenant\Application\Invitations\ManageInvitations;
use App\Modules\Tenant\Infrastructure\Persistence\Models\Invitation;
use App\Modules\Tenant\Infrastructure\Services\NoInvitationNotifier;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\TenantRun;

// Task P2-05: making, renewing and withdrawing invitations take the invitation lock of the workspace, so two requests
// cannot together pass the limit of open invitations. A real race is not repeatable, so the lock is held on a second
// connection and the use cases are expected to wait for it: with a short lock_timeout, waiting is an error (SQLSTATE
// 55P03) and not waiting is a normal answer.

/**
 * Runs the callback while another connection holds the invitation lock of the workspace, and puts everything back in a
 * finally, so a test that fails half-way leaves no lock and no setting behind.
 */
function invitationWithLockHeld(string $tenant, Closure $callback): void
{
    config()->set('database.connections.lock_holder', config('database.connections.pgsql_admin'));
    $holder = DB::connection('lock_holder');
    $holder->beginTransaction();

    try {
        $holder->select("select pg_advisory_xact_lock(hashtext('invitations:' || ?))", [$tenant]);
        DB::statement("set lock_timeout = '300ms'");

        $callback();
    } finally {
        DB::statement('set lock_timeout = 0');
        if ($holder->transactionLevel() > 0) {
            $holder->rollBack();
        }
        DB::purge('lock_holder');
    }
}

/** The SQLSTATE of the database error the callback raises, or null when it raises none. */
function invitationSqlState(Closure $callback): ?string
{
    try {
        $callback();
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return null;
}

it('makes an invitation, sending it again and withdrawing it wait for the invitation lock of the workspace', function () {
    app()->bind(InvitationNotifier::class, NoInvitationNotifier::class);
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());
    $actor = Fx::user();
    Fx::membership($tenant, $actor);
    $member = Fx::membership($tenant, Fx::user(), 'INVITED');
    $invitation = Fx::invitation($tenant, $member);
    $manage = fn (Closure $use) => fn () => TenantRun::as($tenant, fn () => $use(app(ManageInvitations::class), Invitation::query()->findOrFail($invitation)));

    invitationWithLockHeld($tenant, function () use ($manage, $actor) {
        expect(invitationSqlState($manage(fn (ManageInvitations $m) => $m->invite($actor, 'new@example.test', 'New', []))))->toBe('55P03')
            ->and(invitationSqlState($manage(fn (ManageInvitations $m, Invitation $i) => $m->resend($actor, $i))))->toBe('55P03')
            ->and(invitationSqlState($manage(fn (ManageInvitations $m, Invitation $i) => $m->revoke($actor, $i))))->toBe('55P03');
    });

    // Nothing was done while they waited, and with the lock gone the same calls go through.
    expect(Fx::db()->table('invitations')->where('id', $invitation)->value('revoked_at'))->toBeNull()
        ->and(Fx::db()->table('users')->where('email', 'new@example.test')->exists())->toBeFalse()
        ->and(invitationSqlState($manage(fn (ManageInvitations $m) => $m->invite($actor, 'new@example.test', 'New', []))))->toBeNull()
        ->and(Fx::db()->table('users')->where('email', 'new@example.test')->exists())->toBeTrue();
})->group('auth', 'tenant');

it('does not hold the invitation lock of one workspace against another', function () {
    app()->bind(InvitationNotifier::class, NoInvitationNotifier::class);
    $a = Fx::tenant();
    $b = Fx::tenant();
    foreach ([$a, $b] as $tenant) {
        TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());
    }
    $actor = Fx::user();
    Fx::membership($b, $actor);

    invitationWithLockHeld($a, function () use ($b, $actor) {
        expect(invitationSqlState(fn () => TenantRun::as($b, fn () => app(ManageInvitations::class)->invite($actor, 'other@example.test', 'Other', []))))->toBeNull();
    });
})->group('auth', 'tenant');
