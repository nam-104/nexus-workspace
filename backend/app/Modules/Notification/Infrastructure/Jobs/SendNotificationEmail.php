<?php

namespace App\Modules\Notification\Infrastructure\Jobs;

use App\Modules\Notification\Infrastructure\Services\NotificationEmail;
use App\Shared\Infrastructure\Queue\TenantScopedJob;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Symfony\Component\Mailer\Transport\Smtp\SmtpTransport;

/**
 * Sends one person one email of the notifications taken for it, if any of them is still to be told (NotificationEmail).
 *
 * The queue runs it once: a worker that dies may have sent the email already. Only when the mail server surely did not take
 * it (no connection, or it refused) a new job tries again later; after the last one the job fails, and an operator finds it
 * among the failed jobs.
 */
final class SendNotificationEmail implements ShouldQueue, TenantScopedJob
{
    use Queueable;

    /** Seconds before each new try. */
    public const array RETRIES = [60, 600, 3600];

    public int $tries = 1;

    /** @param  list<string>  $ids */
    public function __construct(
        public readonly string $userId,
        public readonly string $membershipId,
        public readonly array $ids,
        public readonly int $retried = 0,
    ) {}

    public function handle(NotificationEmail $email, Dispatcher $jobs): void
    {
        $mail = $email->compose($this->userId, $this->membershipId, $this->ids);
        if ($mail === null) {
            return;
        }
        $offered = false;
        try {
            $transport = Mail::getSymfonyTransport();
            if ($transport instanceof SmtpTransport) {
                // Connected before the email is offered, and anew, so that a server that is away is told apart from one that
                // went silent with the email in its hands.
                $transport->stop();
                $transport->start();
            }
            $offered = true;
            Mail::raw($mail['body'], fn ($message) => $message->to($mail['to'])->subject($mail['subject']));
        } catch (TransportExceptionInterface $e) {
            $refused = ! $offered || ($e instanceof UnexpectedResponseException && $e->getCode() >= 400);
            $wait = self::RETRIES[$this->retried] ?? null;
            if (! $refused || $wait === null) {
                // Not $e itself: the answer of the server may name the address.
                throw new RuntimeException('An email of notifications was '.($refused ? 'not sent' : 'perhaps not sent').': '.$e::class." [{$e->getCode()}]");
            }
            $jobs->dispatch((new self($this->userId, $this->membershipId, $this->ids, $this->retried + 1))->delay($wait)->afterCommit());
        }
    }
}
