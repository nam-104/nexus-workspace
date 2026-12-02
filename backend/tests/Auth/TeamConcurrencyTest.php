<?php

use App\Modules\Organization\Application\Teams\ManageTeams;
use App\Modules\Organization\Infrastructure\Persistence\Models\Team;
use App\Shared\Exceptions\BusinessException;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P2-04: making a team takes the department structure lock (the one deleting a department takes), and changing the
// people of a team or deleting it takes the row lock of the team, so a team is never made in a department that is going
// away, and never gains a member while it is being deleted. A real race is not repeatable, so the lock is held on a
// second connection and the use cases are expected to wait for it: with a short lock_timeout, waiting is an error
// (SQLSTATE 55P03) and not waiting is a normal answer.

/**
 * Runs the callback while another connection holds a lock, taken by $take inside a transaction of its own, and puts
 * everything back in a finally, so a test that fails half-way leaves no lock and no setting behind.
 *
 * @param  Closure(Connection): mixed  $take  what it returns is ignored
 */
function teamWithLockHeld(Closure $take, Closure $callback): void
{
    config()->set('database.connections.lock_holder', config('database.connections.pgsql_admin'));
    $holder = DB::connection('lock_holder');
    $holder->beginTransaction();

    try {
        $take($holder);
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
function teamSqlState(Closure $callback): ?string
{
    try {
        $callback();
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return null;
}

it('makes a team wait for the department structure lock of the workspace', function () {
    $world = ScopeFixtures::world();
    $make = fn () => TenantRun::as($world['tenant'], fn () => app(ManageTeams::class)->create('Late', $world['dept']['SALES']));

    teamWithLockHeld(
        fn ($holder) => $holder->select("select pg_advisory_xact_lock(hashtext('departments:' || ?))", [$world['tenant']]),
        fn () => expect(teamSqlState($make))->toBe('55P03'),
    );

    expect(Fx::db()->table('teams')->where('name', 'Late')->exists())->toBeFalse()
        ->and(teamSqlState($make))->toBeNull()
        ->and(Fx::db()->table('teams')->where('name', 'Late')->exists())->toBeTrue();
})->group('auth', 'tenant');

it('makes adding, removing and deleting wait for the row lock of the team, and lets a rename pass', function () {
    $world = ScopeFixtures::world();
    $team = Fx::team($world['tenant'], $world['dept']['SALES'], 'Busy');
    Fx::teamMember($world['tenant'], $team, $world['emp']['E-field']);
    $manage = fn (Closure $use) => fn () => TenantRun::as($world['tenant'], fn () => $use(app(ManageTeams::class), Team::query()->findOrFail($team)));

    teamWithLockHeld(
        fn ($holder) => $holder->select('select id from teams where id = ? for update', [$team]),
        function () use ($manage, $world) {
            expect(teamSqlState($manage(fn (ManageTeams $m, Team $t) => $m->addMember($t, $world['emp']['E-hq']))))->toBe('55P03')
                ->and(teamSqlState($manage(fn (ManageTeams $m, Team $t) => $m->removeMember($t, $world['emp']['E-field']))))->toBe('55P03')
                ->and(teamSqlState($manage(fn (ManageTeams $m, Team $t) => $m->delete($t))))->toBe('55P03');
        },
    );

    // Nothing was done in the meantime, and with the lock gone the same calls go through.
    expect(Fx::db()->table('team_members')->where('team_id', $team)->count())->toBe(1)
        ->and(teamSqlState($manage(fn (ManageTeams $m, Team $t) => $m->addMember($t, $world['emp']['E-hq']))))->toBeNull()
        ->and(Fx::db()->table('team_members')->where('team_id', $team)->count())->toBe(2);
})->group('auth', 'tenant');

it('does not delete a team that gained a member while the delete waited', function () {
    $world = ScopeFixtures::world();
    $team = Fx::team($world['tenant'], $world['dept']['SALES'], 'Late member');
    $stale = TenantRun::as($world['tenant'], fn () => Team::query()->findOrFail($team));

    // The member arrives after the team was loaded and before the delete takes its lock: the delete must look again.
    Fx::teamMember($world['tenant'], $team, $world['emp']['E-field']);

    expect(fn () => TenantRun::as($world['tenant'], fn () => app(ManageTeams::class)->delete($stale)))
        ->toThrow(BusinessException::class, 'People are still in this team.')
        ->and(Fx::db()->table('teams')->where('id', $team)->value('deleted_at'))->toBeNull();
})->group('auth', 'tenant');
