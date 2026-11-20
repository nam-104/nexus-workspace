<?php

use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Artisan;
use Tests\Support\AuthFlow;
use Tests\Support\Http;
use Tests\Support\Mailbox;
use Tests\Support\SchemaFixtures as Fx;

// The two commands that prepare workspaces for the browser tests that run against the real backend
// (frontend/tests/e2e-real): e2e:seed and e2e:revoke-membership. They are tools of a development or test machine.

beforeEach(function () {
    AuthFlow::reset();
});

afterEach(function () {
    app()['env'] = 'testing';
});

/**
 * Runs a command the way `php artisan` does, then the deferred work it queued (the mails go out when a command finishes
 * successfully; Artisan::call does not fire that event).
 *
 * @param  array<string, mixed>  $arguments
 */
function runCommand(string $command, array $arguments): int
{
    $code = Artisan::call($command, $arguments);

    if ($code === 0) {
        app(DeferredCallbackCollection::class)->invoke();
    }

    return $code;
}

function memberships(string $slug): int
{
    $tenant = Fx::db()->table('tenants')->where('slug', $slug)->value('id');

    return Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->whereNull('deleted_at')->count();
}

it('creates the workspaces for one owner, mails the new account once, and changes nothing when run again', function () {
    $code = runCommand('e2e:seed', ['email' => 'Owner@E2E.test', 'slugs' => ['e2e-alpha', 'e2e-beta']]);

    expect($code)->toBe(0)
        ->and(Fx::db()->table('tenants')->whereIn('slug', ['e2e-alpha', 'e2e-beta'])->count())->toBe(2)
        ->and(Fx::db()->table('users')->where('email', 'owner@e2e.test')->count())->toBe(1)
        ->and(memberships('e2e-alpha'))->toBe(1)
        ->and(Artisan::output())->toContain('e2e-alpha: created')->toContain('e2e-beta: created');

    // The owner is the flag on the membership, on both workspaces, for the one account.
    $owner = Fx::db()->table('users')->where('email', 'owner@e2e.test')->value('id');
    expect(Fx::db()->table('tenant_users')->where('user_id', $owner)->where('is_owner', true)->count())->toBe(2);

    // The first workspace invites the new account; the second only tells the existing owner.
    expect(Mailbox::sent())->toHaveCount(2);

    expect(runCommand('e2e:seed', ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha', 'e2e-beta']]))->toBe(0)
        ->and(Artisan::output())->toContain('e2e-alpha: exists')
        ->and(Fx::db()->table('tenants')->whereIn('slug', ['e2e-alpha', 'e2e-beta'])->count())->toBe(2)
        ->and(Mailbox::sent())->toHaveCount(2);
})->group('auth', 'admin', 'tenant');

it('leaves no password behind: the account cannot sign in until it chooses one from the mail', function () {
    runCommand('e2e:seed', ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha']]);

    Http::send('POST', '/api/v1/auth/tokens', [], ['email' => 'owner@e2e.test', 'password' => 'password', 'device_name' => 'x'])->assertUnprocessable();
    expect(Mailbox::body(Mailbox::sent()[0]))->toContain(config('app.frontend_url').'/reset-password?token=');
})->group('auth', 'tenant');

it('takes an account out of one workspace and leaves its other workspaces alone', function () {
    runCommand('e2e:seed', ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha', 'e2e-beta']]);

    expect(Artisan::call('e2e:revoke-membership', ['email' => 'OWNER@e2e.test', 'slug' => 'e2e-alpha']))->toBe(0)
        ->and(memberships('e2e-alpha'))->toBe(0)
        ->and(memberships('e2e-beta'))->toBe(1);
})->group('auth', 'tenant');

it('refuses to end a membership that does not exist, or of an unknown account or workspace', function () {
    runCommand('e2e:seed', ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha']]);
    Artisan::call('e2e:revoke-membership', ['email' => 'owner@e2e.test', 'slug' => 'e2e-alpha']);

    expect(Artisan::call('e2e:revoke-membership', ['email' => 'owner@e2e.test', 'slug' => 'e2e-alpha']))->toBe(1)
        ->and(Artisan::call('e2e:revoke-membership', ['email' => 'nobody@e2e.test', 'slug' => 'e2e-alpha']))->toBe(1)
        ->and(Artisan::call('e2e:revoke-membership', ['email' => 'owner@e2e.test', 'slug' => 'e2e-unknown']))->toBe(1);
})->group('auth', 'tenant');

it('refuses to run anywhere but a local or test machine', function (string $environment) {
    app()['env'] = $environment;

    expect(runCommand('e2e:seed', ['email' => 'owner@e2e.test', 'slugs' => ['e2e-alpha']]))->toBe(1)
        ->and(Artisan::call('e2e:revoke-membership', ['email' => 'owner@e2e.test', 'slug' => 'e2e-alpha']))->toBe(1)
        ->and(Fx::db()->table('tenants')->where('slug', 'e2e-alpha')->count())->toBe(0)
        ->and(Fx::db()->table('users')->where('email', 'owner@e2e.test')->count())->toBe(0);
})->with(['production', 'staging'])->group('auth', 'tenant');
