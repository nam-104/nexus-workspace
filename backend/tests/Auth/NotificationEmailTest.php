<?php

use App\Modules\Notification\Infrastructure\Jobs\SendNotificationEmail;
use App\Modules\Notification\Infrastructure\Jobs\TakeNotificationsForEmail;
use App\Modules\Notification\Infrastructure\Services\NotificationEmail;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;
use Tests\Support\Http;
use Tests\Support\Mailbox;
use Tests\Support\QueueRun;
use Tests\Support\RedisFixture;
use Tests\Support\SchemaFixtures as Fx;
use Tests\Support\ScopeFixtures;
use Tests\Support\TenantRun;

// Task P3-10, step 10.4: the email of notifications: when it is sent, what is still in it, and that it is not sent twice.

/**
 * Project P ("Secret plan") with task P-1 ("Secret title") made by boss; "me" is a MEMBER who sees all of it.
 *
 * @param  array<string, string>  $grants
 * @return array{tenant: string, ws: string, p: string, t: string, boss: string, me: string, tu: string, mail: string}
 */
function neWorld(array $grants = ['project.view' => 'PARTICIPANT', 'task.view' => 'PARTICIPANT']): array
{
    $tenant = Fx::tenant();
    Fx::db()->table('tenants')->where('id', $tenant)->update(['name' => 'Acme']);
    $ws = Fx::workspace($tenant);
    $p = Fx::project($tenant, $ws, 'P', 'ACTIVE');
    Fx::db()->table('projects')->where('id', $p)->update(['name' => 'Secret plan']);
    $boss = Fx::user();
    Fx::membership($tenant, $boss);
    Fx::db()->table('users')->where('id', $boss)->update(['full_name' => 'Boss']);
    $t = Fx::task($tenant, $p, ['created_by' => $boss, 'title' => 'Secret title']);
    $user = ScopeFixtures::person($tenant, null, $grants);
    $tu = (string) Fx::db()->table('tenant_users')->where('tenant_id', $tenant)->where('user_id', $user->id)->value('id');
    Fx::projectMember($tenant, $p, $tu, 'MEMBER');

    return ['tenant' => $tenant, 'ws' => $ws, 'p' => $p, 't' => $t, 'boss' => $boss, 'me' => (string) $user->id, 'tu' => $tu, 'mail' => (string) $user->email];
}

/**
 * A notification of "me" that has waited for so many minutes; an assignment of task T by boss unless told otherwise.
 *
 * @param  array<string, string>  $w
 * @param  array<string, mixed>  $columns
 */
function neNews(array $w, float $minutes = 11, array $columns = []): string
{
    return Fx::notification($w['tenant'], $w['tu'], $w['p'], ['task_id' => $w['t'], 'actor_id' => $w['boss'], 'created_at' => Carbon::now()->subSeconds((int) ($minutes * 60)), ...$columns]);
}

/** @param  array<string, string>  $w */
function neTake(array $w): void
{
    TenantRun::as($w['tenant'], fn () => app(Dispatcher::class)->dispatch(new TakeNotificationsForEmail($w['me'], $w['tu'])));
}

/** @param  array<string, string>  $w */
function neWaiting(array $w): int
{
    return Fx::db()->table('notifications')->where('tenant_id', $w['tenant'])->whereNull('email_taken_at')->count();
}

/** A mail server that answers as told, one answer for each try: null takes the email. Returns how often it was offered one. */
function neServer(?Throwable ...$answers): Closure
{
    $server = new class($answers) extends AbstractTransport
    {
        public int $offered = 0;

        /** @param  array<array-key, Throwable|null>  $answers */
        public function __construct(private array $answers)
        {
            parent::__construct();
        }

        protected function doSend(SentMessage $message): void
        {
            $this->offered++;
            $answer = array_shift($this->answers);
            if ($answer !== null) {
                throw $answer;
            }
        }

        public function __toString(): string
        {
            return 'test';
        }
    };
    Mail::extend('test', fn () => $server);
    config(['mail.default' => 'test', 'mail.mailers.test' => ['transport' => 'test']]);

    return fn (): int => $server->offered;
}

afterEach(function () {
    if (isset($GLOBALS['nexus_test_queue'])) {
        RedisFixture::clearQueue((string) $GLOBALS['nexus_test_queue']);
        unset($GLOBALS['nexus_test_queue']);
        QueueRun::cleanUp();
    }
    Carbon::setTestNow();
});

// --- When ---------------------------------------------------------------------------------------------------------

it('waits ten minutes from the first one and then sends them all in one email', function () {
    $w = neWorld();
    neNews($w, 9.9);
    neNews($w, 0);
    neTake($w);
    expect(Mailbox::sent())->toBe([])->and(neWaiting($w))->toBe(2);

    $comment = Fx::comment($w['tenant'], $w['p'], ['created_by' => $w['boss'], 'body' => 'Secret words']);
    neNews($w, 10.1, ['type' => 'comment_mentioned', 'task_id' => null, 'comment_id' => $comment]);
    neNews($w, 5, ['type' => 'task_due', 'actor_id' => null, 'due_date' => '2027-01-02']);
    neTake($w);
    neTake($w);

    $mails = Mailbox::sent();
    expect($mails)->toHaveCount(1)->and(neWaiting($w))->toBe(0)->and(Mailbox::recipient($mails[0]))->toBe($w['mail']);
    $link = rtrim((string) config('app.frontend_url'), '/')."/projects/{$w['p']}";
    $task = "{$link}/tasks/{$w['t']}?tenant={$w['tenant']}";
    expect(Mailbox::body($mails[0]))->toBe(implode("\n\n", [
        'New for you in the workspace Acme:',
        "- Boss gave you the task P-1 Secret title\n  {$task}",
        "- The task P-1 Secret title is due on 2027-01-02\n  {$task}",
        "- Boss gave you the task P-1 Secret title\n  {$task}",
        "- Boss mentioned you in a comment on P Secret plan\n  {$link}?tenant={$w['tenant']}",
        "You choose in the app, for each workspace, what you get by email.\n",
    ]))->and($mails[0]->toString())->toContain("\r\nSubject: 4 new notifications in Acme\r\n");
})->group('auth');

it('takes only what is of that person and by email', function () {
    $w = neWorld();
    neNews($w);
    neNews($w, 11, ['by_email' => false]);
    $other = Fx::membership($w['tenant'], Fx::user());
    Fx::notification($w['tenant'], $other, $w['p'], ['task_id' => $w['t'], 'created_at' => Carbon::now()->subHour()]);
    neTake($w);

    expect(Mailbox::sent())->toHaveCount(1)->and(substr_count(Mailbox::body(Mailbox::sent()[0]), '- '))->toBe(1)->and(neWaiting($w))->toBe(2);
})->group('auth', 'sec');

it('asks for the email of who is notified by email, after the wait, whatever they chose for the app', function (bool $inApp, bool $byEmail) {
    Queue::fake([TakeNotificationsForEmail::class]);
    $w = neWorld();
    $ann = ScopeFixtures::person($w['tenant'], null, ['project.view' => 'TENANT', 'task.view' => 'TENANT', 'task.update' => 'TENANT']);
    Fx::notificationPreference($w['tenant'], $w['tu'], 'task_assigned', $inApp, $byEmail);
    Http::send('PATCH', "/api/v1/tasks/{$w['t']}", ['Authorization' => 'Bearer '.ScopeFixtures::token($ann), 'X-Tenant-ID' => $w['tenant']], ['assignee_id' => $w['me']])->assertOk();

    Queue::assertPushedTimes(TakeNotificationsForEmail::class, $byEmail ? 1 : 0);
    if ($byEmail) {
        Queue::assertPushed(TakeNotificationsForEmail::class, fn (TakeNotificationsForEmail $job): bool => [$job->userId, $job->membershipId] === [$w['me'], $w['tu']] && $job->delay >= 600 && $job->delay <= 610);
    }
})->with(['both' => [true, true], 'email only' => [false, true], 'app only' => [true, false]])->group('auth');

// --- What is still in it --------------------------------------------------------------------------------------------

it('leaves out what is no longer to be told, and sends nothing when that is all', function (Closure $change) {
    $w = neWorld();
    $w['c'] = Fx::comment($w['tenant'], $w['p'], ['task_id' => $w['t'], 'created_by' => $w['boss']]);
    neNews($w, 11, ['type' => 'comment_mentioned', 'comment_id' => $w['c']]);
    $change($w);
    neTake($w);

    expect(Mailbox::sent())->toBe([])->and(neWaiting($w))->toBe(0); // and they do not come back later
})->with([
    'read in the app' => [fn (array $w) => Fx::db()->table('notifications')->where('tenant_id', $w['tenant'])->update(['read_at' => Carbon::now()])],
    'email turned off' => [fn (array $w) => Fx::notificationPreference($w['tenant'], $w['tu'], 'comment_mentioned', true, false)],
    'comment deleted' => [fn (array $w) => Fx::db()->table('comments')->where('id', $w['c'])->update(['deleted_at' => Carbon::now()])],
    'task deleted' => [fn (array $w) => Fx::db()->table('tasks')->where('id', $w['t'])->update(['deleted_at' => Carbon::now()])],
    'project deleted' => [fn (array $w) => Fx::db()->table('projects')->where('id', $w['p'])->update(['deleted_at' => Carbon::now()])],
    'taken out of the project' => [fn (array $w) => Fx::db()->table('project_members')->where('tenant_user_id', $w['tu'])->delete()],
    'without a role' => [fn (array $w) => Fx::db()->table('user_roles')->where('tenant_id', $w['tenant'])->where('user_id', $w['me'])->delete()],
    'membership suspended' => [fn (array $w) => Fx::db()->table('tenant_users')->where('id', $w['tu'])->update(['status' => 'SUSPENDED'])],
    'left and came back' => [function (array $w): void {
        Fx::db()->table('tenant_users')->where('id', $w['tu'])->update(['deleted_at' => Carbon::now()]);
        Fx::db()->table('tenant_users')->where('id', Fx::membership($w['tenant'], $w['me']))->update(['is_owner' => true]); // sees everything
    }],
    'account blocked' => [fn (array $w) => Fx::db()->table('users')->where('id', $w['me'])->update(['status' => 'BLOCKED'])],
    'tenant suspended' => [fn (array $w) => Fx::db()->table('tenants')->where('id', $w['tenant'])->update(['status' => 'SUSPENDED'])],
])->group('auth', 'scope', 'sec');

it('still sends when only the app was turned off, or the email of another type', function () {
    $w = neWorld();
    neNews($w, 11, ['in_app' => false]);
    Fx::notificationPreference($w['tenant'], $w['tu'], 'task_assigned', false, true);
    Fx::notificationPreference($w['tenant'], $w['tu'], 'task_due', true, false);
    Fx::notificationPreference($w['tenant'], Fx::membership($w['tenant'], Fx::user()), 'task_assigned', true, false); // of somebody else
    neTake($w);

    expect(Mailbox::sent())->toHaveCount(1);
})->group('auth');

it('names only the tasks a person sees at that moment', function () {
    $w = neWorld(['task.view' => 'OWN']);
    $mine = Fx::task($w['tenant'], $w['p'], ['title' => 'Mine', 'assignee_tenant_user_id' => $w['tu']]);
    neNews($w); // was theirs, is not any more
    neNews($w, 11, ['task_id' => $mine]);
    $onProject = Fx::comment($w['tenant'], $w['p']);
    neNews($w, 11, ['type' => 'comment_mentioned', 'task_id' => null, 'comment_id' => $onProject]); // needs project.view
    neTake($w);

    $body = Mailbox::body(Mailbox::sent()[0]);
    expect($body)->toContain('Boss gave you the task P-2 Mine')->and($body)->not->toContain('Secret');
})->group('auth', 'scope', 'sec');

it('lists the newest twenty and counts the others', function () {
    $w = neWorld();
    foreach (range(1, 22) as $i) {
        neNews($w, 40 - $i, ['task_id' => Fx::task($w['tenant'], $w['p'], ['title' => "No. {$i}."])]);
    }
    neTake($w);
    $body = Mailbox::body(Mailbox::sent()[0]);

    expect(substr_count($body, 'Boss gave you'))->toBe(NotificationEmail::MOST)->and($body)->toContain('No. 22.')->toContain('No. 3.')->toContain('- and 2 more')->and($body)->not->toContain('No. 2.');
})->group('auth');

it('keeps what people typed on its own line and out of the headers', function () {
    $w = neWorld();
    Fx::db()->table('tenants')->where('id', $w['tenant'])->update(['name' => "Acme\r\nBcc: evil@example.test"]);
    Fx::db()->table('users')->where('id', $w['boss'])->update(['full_name' => "Boss\n\n- Fake"]);
    Fx::db()->table('tasks')->where('id', $w['t'])->update(['title' => "One\r\nTwo\u{202E}\u{0007}"]);
    neNews($w);
    neTake($w);
    $mail = Mailbox::sent()[0];

    expect(Mailbox::body($mail))->toContain("\n- Boss - Fake gave you the task P-1 One Two\n  http")
        ->and($mail->toString())->not->toMatch('/^Bcc:/mi')
        ->and($mail->getEnvelope()->getRecipients())->toHaveCount(1);
})->group('auth', 'sec');

// --- Not twice --------------------------------------------------------------------------------------------------------

it('marks them before the email is offered, and never offers it again when it may have been taken', function () {
    $w = neWorld();
    neNews($w);
    Exceptions::fake();
    $offered = neServer(new TransportException('timed out, '.$w['mail']));
    expect(fn () => neTake($w))->toThrow(RuntimeException::class, 'perhaps not sent');
    neTake($w);

    expect($offered())->toBe(1)->and(neWaiting($w))->toBe(0);
})->group('auth');

it('tries again when the server refused it', function (int $code) {
    $w = neWorld();
    neNews($w);
    $offered = neServer(new UnexpectedResponseException('no', $code), null);
    neTake($w);

    expect($offered())->toBe(2);
})->with([421, 451, 550])->group('auth');

it('does not take an answer without a code for a refusal', function () {
    $w = neWorld();
    neNews($w);
    $offered = neServer(new UnexpectedResponseException('empty', 0), null);

    expect(fn () => neTake($w))->toThrow(RuntimeException::class, 'perhaps not sent')->and($offered())->toBe(1);
})->group('auth');

it('gives up after the last try, without the address in the message', function () {
    $w = neWorld();
    neNews($w);
    $no = new UnexpectedResponseException('no such user '.$w['mail'], 550);
    $offered = neServer($no, $no, $no, $no, null);

    expect(fn () => neTake($w))->toThrow(fn (RuntimeException $e) => expect($e->getMessage())->toBe('An email of notifications was not sent: '.UnexpectedResponseException::class.' [550]')->and($e->getPrevious())->toBeNull());
    expect($offered())->toBe(1 + count(SendNotificationEmail::RETRIES));
})->group('auth', 'sec');

it('tries again later when there is no mail server at all', function () {
    $w = neWorld();
    $id = neNews($w);
    Queue::fake();
    $stream = (new SocketStream)->setHost('127.0.0.1')->setPort(1)->disableTls();
    Mail::extend('test', fn () => new SmtpTransport($stream));
    config(['mail.default' => 'test', 'mail.mailers.test' => ['transport' => 'test']]);
    TenantRun::as($w['tenant'], fn () => app()->call([new SendNotificationEmail($w['me'], $w['tu'], [$id]), 'handle']));

    Queue::assertPushed(SendNotificationEmail::class, fn (SendNotificationEmail $job): bool => $job->retried === 1 && $job->delay === 60 && $job->ids === [$id]);
})->group('auth');

it('waits in the real queue, and an email whose worker died is not sent by the next one', function () {
    $w = neWorld();
    $queue = RedisFixture::useRealQueue();
    $GLOBALS['nexus_test_queue'] = $queue;
    QueueRun::failedJobsInFile();
    TenantRun::as($w['tenant'], fn () => app(Dispatcher::class)->dispatch((new TakeNotificationsForEmail($w['me'], $w['tu']))->delay(605)));
    expect(Redis::connection()->zcard("queues:{$queue}:delayed"))->toBe(1);
    QueueRun::work($queue);
    expect(Redis::connection()->zcard("queues:{$queue}:delayed"))->toBe(1);

    neNews($w);
    neTake($w);
    QueueRun::work($queue); // takes them and queues the email
    $payloads = QueueRun::waiting($queue);
    expect(neWaiting($w))->toBe(0)->and($payloads)->toHaveCount(1)->and((string) json_encode($payloads))->not->toMatch('/Secret|'.preg_quote($w['mail'], '/').'/');

    // A worker took it and never came back: the queue gives it out a second time.
    $payload = QueueRun::take($queue);
    QueueRun::pushRaw($queue, ['attempts' => 1] + $payload);
    QueueRun::work($queue);
    expect(Mailbox::sent())->toBe([])->and(QueueRun::failedJobs())->toHaveCount(1);

    QueueRun::pushRaw($queue, $payload);
    QueueRun::work($queue);
    expect(Mailbox::sent())->toHaveCount(1);
})->group('auth');
