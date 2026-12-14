<?php

use App\Modules\Authorization\Application\Roles\ProvisionSystemRoles;
use App\Modules\Tenant\Application\Invitations\ManageInvitations;
use App\Modules\Tenant\Infrastructure\Jobs\SendInvitationMail;
use App\Shared\Infrastructure\Queue\TenantScopedJob;
use App\Shared\MultiTenancy\Exceptions\TenantContextNotFoundException;
use App\Shared\MultiTenancy\TenantContext;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Queue\Queue as BaseQueue;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Http;
use Tests\Support\Mailbox;
use Tests\Support\QueueRun;
use Tests\Support\RedisFixture;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P2-05, step 5.4: the mail of an invitation goes through the queue, as a job of the tenant that made the invitation,
// after the transaction committed, and the routes that cause mail are limited. Most cases run the real application with
// the default queue (sync) and read the mail from the array mailer; the cases about the payload and the worker use the real
// Redis queue and the real worker.

/** The e-mail address of the invitations in these cases. */
const MAIL_INVITEE = 'binh@example.test';

const MAIL_URI = '/api/v1/invitations';

/**
 * A workspace with its built-in roles and a person who may invite (and what else is granted).
 *
 * @param  array<string, string>  $grants  permission => scope
 * @return array{tenant: string, token: string, user: string}
 */
function mailWorkspace(array $grants = ['member.invite' => 'TENANT']): array
{
    $tenant = Fx::tenant();
    TenantRun::as($tenant, fn () => app(ProvisionSystemRoles::class)());
    $person = ScopeFixtures::person($tenant, null, $grants);

    return ['tenant' => $tenant, 'token' => ScopeFixtures::token($person), 'user' => (string) $person->id];
}

/**
 * @param  array<string, mixed>  $body
 * @return TestResponse<Response>
 */
function mailCall(string $token, string $tenant, string $method, string $uri, array $body = []): TestResponse
{
    return Http::send($method, $uri, ['Authorization' => 'Bearer '.$token, 'X-Tenant-ID' => $tenant], $body);
}

/**
 * Sends the invitations through the real Redis queue: the request only queues them, the worker sends.
 */
function useRedisForInvitations(): string
{
    $queue = RedisFixture::useRealQueue();
    config(['queue.default' => 'redis', 'queue.connections.redis.queue' => $queue]);
    QueueRun::failedJobsInFile();
    $GLOBALS['nexus_test_queue'] = $queue;

    return $queue;
}

/**
 * @param  array{tenant: string, token: string, user: string}  $workspace
 * @return TestResponse<Response>
 */
function mailInvite(array $workspace, string $email = MAIL_INVITEE): TestResponse
{
    return mailCall($workspace['token'], $workspace['tenant'], 'POST', MAIL_URI, ['email' => $email, 'full_name' => 'Binh Tran']);
}

/**
 * @param  array{tenant: string, token: string, user: string}  $workspace
 * @return TestResponse<Response>
 */
function mailResend(array $workspace, string $invitationId): TestResponse
{
    return mailCall($workspace['token'], $workspace['tenant'], 'POST', MAIL_URI.'/'.$invitationId.'/resend');
}

afterEach(function () {
    if (isset($GLOBALS['nexus_test_queue'])) {
        RedisFixture::clearQueue((string) $GLOBALS['nexus_test_queue']);
        unset($GLOBALS['nexus_test_queue']);
        QueueRun::cleanUp();
    }
    Carbon::setTestNow();
});

// --- The mail ----------------------------------------------------------------------------------------------------

it('mails the person a link with the token that opens exactly this invitation', function () {
    $w = mailWorkspace();
    $name = (string) Fx::db()->table('tenants')->where('id', $w['tenant'])->value('name');

    $id = mailInvite($w)->assertCreated()->json('data.id');

    $mails = Mailbox::sent();
    expect($mails)->toHaveCount(1);
    $body = Mailbox::body($mails[0]);
    $token = Mailbox::token($body);

    expect(Mailbox::recipient($mails[0]))->toBe(MAIL_INVITEE)
        ->and($body)->toContain($name)
        ->and($body)->toContain(rtrim((string) config('app.frontend_url'), '/').'/accept-invitation?token='.$token)
        ->and($token)->toMatch('/^[0-9a-f]{64}$/')
        ->and(Fx::db()->table('invitations')->where('id', $id)->value('token_hash'))->toBe(hash('sha256', $token));

    // The link is what the person opens: the token from the mail is accepted by the public route.
    Http::send('POST', '/api/v1/invitations/inspect', [], ['token' => $token])->assertOk()->assertJsonPath('data.needs_password', true);
})->group('auth', 'tenant');

it('puts only the token in the link: no address, no workspace id, no invitation id', function () {
    $w = mailWorkspace();
    $id = mailInvite($w)->assertCreated()->json('data.id');

    $link = preg_match('/(https?:\/\/\S+accept-invitation\S*)/', Mailbox::body(Mailbox::sent()[0]), $found) === 1 ? $found[1] : '';

    expect($link)->toContain('?token=')
        ->and(strlen((string) parse_url($link, PHP_URL_QUERY)))->toBe(strlen('token=') + 64)
        ->and(str_contains($link, urlencode(MAIL_INVITEE)) || str_contains($link, $w['tenant']) || str_contains($link, $id))->toBeFalse();
})->group('auth', 'tenant');

it('mails a new link when the invitation is sent again, and the earlier link stops working', function () {
    $w = mailWorkspace();
    $id = mailInvite($w)->assertCreated()->json('data.id');
    $first = Mailbox::token(Mailbox::body(Mailbox::sent()[0]));

    mailResend($w, $id)->assertOk();

    $mails = Mailbox::sent();
    $second = Mailbox::token(Mailbox::body($mails[1]));
    expect($mails)->toHaveCount(2)
        ->and($second)->not->toBe($first)
        ->and(Mailbox::recipient($mails[1]))->toBe(MAIL_INVITEE);

    Http::send('POST', '/api/v1/invitations/inspect', [], ['token' => $first])->assertNotFound();
    Http::send('POST', '/api/v1/invitations/inspect', [], ['token' => $second])->assertOk();
})->group('auth', 'tenant');

it('sends no mail for an invitation that is refused', function () {
    config(['invitations.max_open' => 1]);
    $w = mailWorkspace();
    mailInvite($w)->assertCreated();

    mailInvite($w, 'other@example.test')->assertStatus(409)->assertJsonPath('error.code', 'invitation_limit_reached');
    mailInvite($w)->assertStatus(409)->assertJsonPath('error.code', 'invitation_exists');

    expect(Mailbox::sent())->toHaveCount(1);
})->group('auth', 'tenant');

// --- The job -------------------------------------------------------------------------------------------------------

it('is a job of the tenant, with an encrypted payload', function () {
    expect(class_implements(SendInvitationMail::class))->toContain(TenantScopedJob::class)->toContain(ShouldBeEncrypted::class);
    expect((new SendInvitationMail('id', 'token'))->afterCommit)->toBeTrue();
})->group('auth', 'tenant');

it('does not send a mail for an invitation that was withdrawn, accepted, sent again or has expired since it was queued', function () {
    $w = mailWorkspace();
    $id = mailInvite($w)->assertCreated()->json('data.id');
    $token = Mailbox::token(Mailbox::body(Mailbox::sent()[0]));
    $job = fn () => TenantRun::as($w['tenant'], fn () => (new SendInvitationMail($id, $token))->handle());

    // Still open and the token is the current one: it is sent (a second time here, because the first was sent at once).
    $job();
    expect(Mailbox::sent())->toHaveCount(2);

    // Sent again: the queued link is an old one.
    mailResend($w, $id)->assertOk();
    $job();
    expect(Mailbox::sent())->toHaveCount(3);

    // Expired.
    $current = Mailbox::token(Mailbox::body(Mailbox::sent()[2]));
    Fx::db()->table('invitations')->where('id', $id)->update(['expires_at' => now()->subMinute()]);
    TenantRun::as($w['tenant'], fn () => (new SendInvitationMail($id, $current))->handle());
    expect(Mailbox::sent())->toHaveCount(3);

    // Withdrawn.
    Fx::db()->table('invitations')->where('id', $id)->update(['expires_at' => now()->addDay(), 'revoked_at' => now()]);
    TenantRun::as($w['tenant'], fn () => (new SendInvitationMail($id, $current))->handle());
    expect(Mailbox::sent())->toHaveCount(3);

    // Accepted.
    Fx::db()->table('invitations')->where('id', $id)->update(['revoked_at' => null, 'accepted_at' => now()]);
    TenantRun::as($w['tenant'], fn () => (new SendInvitationMail($id, $current))->handle());
    expect(Mailbox::sent())->toHaveCount(3);
})->group('auth', 'tenant');

it('does nothing for an invitation of another workspace', function () {
    $a = mailWorkspace();
    $b = mailWorkspace();
    $id = mailInvite($a)->assertCreated()->json('data.id');
    $token = Mailbox::token(Mailbox::body(Mailbox::sent()[0]));

    TenantRun::as($b['tenant'], fn () => (new SendInvitationMail($id, $token))->handle());

    expect(Mailbox::sent())->toHaveCount(1);
})->group('auth', 'tenant', 'sec');

it('refuses to be queued outside a tenant', function () {
    $queue = useRedisForInvitations();

    expect(function () use ($queue) {
        dispatch((new SendInvitationMail('id', str_repeat('a', 64)))->onConnection('redis')->onQueue($queue));
    })->toThrow(TenantContextNotFoundException::class);

    expect(Queue::connection('redis')->size($queue))->toBe(0);
})->group('auth', 'tenant', 'sec', 'redis');

// --- Through the real queue ----------------------------------------------------------------------------------------

it('queues the mail with the tenant in the payload and the token nowhere in it, and sends it when the worker runs', function () {
    $queue = useRedisForInvitations();
    $w = mailWorkspace();

    $id = mailInvite($w)->assertCreated()->json('data.id');

    // The request only queued it: nothing is sent yet, and the payload names the tenant but not the token.
    $payload = QueueRun::waiting($queue);
    $stored = (string) Fx::db()->table('invitations')->where('id', $id)->value('token_hash');
    expect(Mailbox::sent())->toBe([])
        ->and($payload)->toHaveCount(1)
        ->and($payload[0]['tenant_id'])->toBe($w['tenant'])
        ->and($payload[0]['data']['tenant_id'])->toBe($w['tenant'])
        ->and($payload[0]['displayName'])->toBe(SendInvitationMail::class)
        ->and(json_encode($payload))->not->toContain($stored);

    QueueRun::work($queue);

    $mails = Mailbox::sent();
    expect($mails)->toHaveCount(1);
    $token = Mailbox::token(Mailbox::body($mails[0]));
    expect(hash('sha256', $token))->toBe($stored)
        ->and(json_encode($payload))->not->toContain($token)
        ->and(app(TenantContext::class)->current())->toBeNull()
        ->and(DB::transactionLevel())->toBe(0);
})->group('auth', 'tenant', 'sec', 'redis');

it('sends each job inside the workspace that queued it, one worker for several workspaces', function () {
    $queue = useRedisForInvitations();
    $a = mailWorkspace();
    $b = mailWorkspace();
    Fx::db()->table('tenants')->where('id', $a['tenant'])->update(['name' => 'Alpha Works']);
    Fx::db()->table('tenants')->where('id', $b['tenant'])->update(['name' => 'Beta Works']);

    mailInvite($a, 'first@example.test')->assertCreated();
    mailInvite($b, 'second@example.test')->assertCreated();
    mailInvite($a, 'third@example.test')->assertCreated();

    QueueRun::work($queue, 3);

    $by = [];
    foreach (Mailbox::sent() as $mail) {
        $by[Mailbox::recipient($mail)] = Mailbox::body($mail);
    }
    expect($by)->toHaveCount(3)
        ->and($by['first@example.test'])->toContain('Alpha Works')
        ->and(str_contains($by['first@example.test'], 'Beta Works'))->toBeFalse()
        ->and($by['second@example.test'])->toContain('Beta Works')
        ->and(str_contains($by['second@example.test'], 'Alpha Works'))->toBeFalse()
        ->and($by['third@example.test'])->toContain('Alpha Works')
        ->and(app(TenantContext::class)->current())->toBeNull();
})->group('auth', 'tenant', 'sec', 'redis');

it('queues nothing when the transaction that made the invitation is rolled back', function () {
    $queue = useRedisForInvitations();
    // The connection's own after_commit (on for Redis, see config/queue.php) is switched off, so what holds the mail back is the application's: the notifier is
    // called after the commit and the job asks to be queued after it.
    (new ReflectionProperty(BaseQueue::class, 'dispatchAfterCommit'))->setValue(Queue::connection('redis'), false);
    $w = mailWorkspace();

    expect(fn () => TenantRun::as($w['tenant'], function () use ($w) {
        // The same code the route runs, inside a larger transaction that fails afterwards.
        app(ManageInvitations::class)->invite($w['user'], MAIL_INVITEE, 'Binh Tran', []);
        throw new RuntimeException('rolled back');
    }))->toThrow(RuntimeException::class, 'rolled back');

    expect(Queue::connection('redis')->size($queue))->toBe(0)
        ->and(Fx::db()->table('invitations')->count())->toBe(0);
    QueueRun::work($queue, 0);
    expect(Mailbox::sent())->toBe([]);
})->group('auth', 'tenant', 'redis');

it('queues the mail only once the invitation is committed: the worker can read it', function () {
    $queue = useRedisForInvitations();
    $w = mailWorkspace();

    mailInvite($w)->assertCreated();

    // A job that was queued before the commit would find no invitation and send nothing.
    QueueRun::work($queue);
    expect(Mailbox::sent())->toHaveCount(1);
})->group('auth', 'tenant', 'redis');

it('keeps the token out of the log, also when the mail cannot be sent', function () {
    $queue = useRedisForInvitations();
    $log = tempnam(sys_get_temp_dir(), 'nexus-log-');
    config([
        'logging.default' => 'single', 'logging.channels.single.path' => $log, 'logging.channels.single.level' => 'debug',
        'mail.default' => 'broken', 'mail.mailers.broken' => ['transport' => 'smtp', 'host' => '127.0.0.1', 'port' => 1, 'timeout' => 1],
    ]);
    $w = mailWorkspace();

    mailInvite($w)->assertCreated();

    // The token exists only inside the encrypted payload: the test opens it the way the worker does, to know what to look for.
    $queued = QueueRun::waiting($queue)[0];
    $job = unserialize(Crypt::decrypt($queued['data']['command']));
    $token = (string) (new ReflectionProperty($job, 'token'))->getValue($job);
    expect($token)->toMatch('/^[0-9a-f]{64}$/');

    QueueRun::work($queue);

    // The mail failed (the attempt was reported with the job in it) and neither the log nor the queue holds the token.
    $written = (string) file_get_contents($log);
    @unlink($log);
    expect($written)->toContain('SendInvitationMail')
        ->and($written)->not->toContain($token)
        ->and($written)->not->toContain(hash('sha256', $token))
        ->and(json_encode(QueueRun::waiting($queue)))->not->toContain($token);
})->group('auth', 'tenant', 'sec', 'redis');

// --- Limits --------------------------------------------------------------------------------------------------------

it('stops one person from inviting faster than the limit, with 429 and Retry-After, and sends nothing for the refused ones', function () {
    config(['invitations.send_per_minute' => 2]);
    $w = mailWorkspace();

    mailInvite($w, 'one@example.test')->assertCreated();
    mailInvite($w, 'two@example.test')->assertCreated();
    $refused = mailInvite($w, 'three@example.test');

    $refused->assertStatus(429);
    expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(0)
        ->and(Mailbox::sent())->toHaveCount(2)
        ->and(Fx::db()->table('invitations')->count())->toBe(2)
        ->and(Fx::db()->table('users')->where('email', 'three@example.test')->exists())->toBeFalse();
})->group('auth', 'tenant', 'sec');

it('counts each person of the workspace on their own, and lets the person go on when the minute is over', function () {
    config(['invitations.send_per_minute' => 1]);
    $w = mailWorkspace();
    $colleague = ScopeFixtures::person($w['tenant'], null, ['member.invite' => 'TENANT']);
    $other = ['tenant' => $w['tenant'], 'token' => ScopeFixtures::token($colleague), 'user' => (string) $colleague->id];

    mailInvite($w, 'one@example.test')->assertCreated();
    mailInvite($w, 'two@example.test')->assertStatus(429);
    mailInvite($other, 'three@example.test')->assertCreated();

    Carbon::setTestNow(now()->addSeconds(61));
    mailInvite($w, 'four@example.test')->assertCreated();
})->group('auth', 'tenant');

it('stops one invitation from being sent again too often, whatever the number of open invitations', function () {
    config(['invitations.resend_per_invitation' => 2]);
    $w = mailWorkspace();
    $id = mailInvite($w)->assertCreated()->json('data.id');
    $other = mailInvite($w, 'other@example.test')->assertCreated()->json('data.id');

    mailResend($w, $id)->assertOk();
    mailResend($w, $id)->assertOk();
    $refused = mailResend($w, $id);

    $refused->assertStatus(429);
    expect((int) $refused->headers->get('Retry-After'))->toBeGreaterThan(0)
        // 2 invitations + 2 sent again; the refused one sent nothing and kept the token of the last one.
        ->and(Mailbox::sent())->toHaveCount(4);
    $kept = Fx::db()->table('invitations')->where('id', $id)->value('token_hash');
    expect($kept)->toBe(hash('sha256', Mailbox::token(Mailbox::body(Mailbox::sent()[3]))));

    // Another invitation is not held back by it, and this one can be sent again when the window is over.
    mailResend($w, $other)->assertOk();
    Carbon::setTestNow(now()->addMinutes(61));
    mailResend($w, $id)->assertOk();
})->group('auth', 'tenant', 'sec');

it('also limits how many invitations of one person may be sent again in a minute, even for different invitations', function () {
    config(['invitations.send_per_minute' => 2]);
    $w = mailWorkspace();
    $ids = [];
    foreach (['a', 'b', 'c'] as $letter) {
        $ids[] = TenantRun::as($w['tenant'], fn () => app(ManageInvitations::class)->invite($w['user'], "$letter@example.test", 'Person '.$letter, []))->id;
    }

    mailResend($w, $ids[0])->assertOk();
    mailResend($w, $ids[1])->assertOk();
    mailResend($w, $ids[2])->assertStatus(429);
})->group('auth', 'tenant', 'sec');

it('does not count a request that is refused before it can send: no permission, not signed in', function () {
    config(['invitations.send_per_minute' => 1]);
    $w = mailWorkspace(['member.view' => 'TENANT']);

    foreach (range(1, 4) as $i) {
        mailInvite($w, "p$i@example.test")->assertForbidden();
    }
    Http::send('POST', MAIL_URI, ['X-Tenant-ID' => $w['tenant']], ['email' => MAIL_INVITEE, 'full_name' => 'Binh Tran'])->assertUnauthorized();

    expect(Mailbox::sent())->toBe([]);
})->group('auth', 'tenant', 'sec');
