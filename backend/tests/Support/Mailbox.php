<?php

namespace Tests\Support;

use LogicException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;

/**
 * The mail the application sent during a test (the "array" mailer keeps it in memory).
 */
final class Mailbox
{
    /**
     * @return list<SentMessage>
     */
    public static function sent(): array
    {
        $transport = app('mailer')->getSymfonyTransport();

        if (! method_exists($transport, 'messages')) {
            throw new LogicException('The mailer of this test is not the array mailer.');
        }

        return array_values($transport->messages()->all());
    }

    public static function body(SentMessage $mail): string
    {
        $message = $mail->getOriginalMessage();

        if (! $message instanceof Email) {
            throw new LogicException('The message is not an e-mail.');
        }

        return (string) $message->getTextBody();
    }

    public static function recipient(SentMessage $mail): string
    {
        return $mail->getEnvelope()->getRecipients()[0]->getAddress();
    }

    /**
     * The reset token in a message body ('' when there is none).
     */
    public static function token(string $body): string
    {
        return preg_match('/token=([a-f0-9]{64})/', $body, $found) === 1 ? $found[1] : '';
    }

    /**
     * The reset token in the only mail sent so far.
     */
    public static function onlyToken(): string
    {
        $mails = self::sent();

        if (count($mails) !== 1) {
            throw new LogicException('Expected exactly one mail, found '.count($mails).'.');
        }

        return self::token(self::body($mails[0]));
    }
}
