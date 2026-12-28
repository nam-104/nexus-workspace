<?php

namespace Tests\Support;

use Ratchet\RFC6455\Messaging\CloseFrameChecker;
use Ratchet\RFC6455\Messaging\Frame;
use Ratchet\RFC6455\Messaging\MessageBuffer;
use Ratchet\RFC6455\Messaging\MessageInterface;
use RuntimeException;

/**
 * A client of the ReverbServer that speaks the Pusher protocol, one call after the other. The frames are those of
 * ratchet/rfc6455, which Reverb itself uses (ratchet/pawl, the usual client, needs an older guzzlehttp/psr7).
 */
final class WebSocketClient
{
    public readonly string $socketId;

    /** @var resource */
    private $stream;

    private MessageBuffer $frames;

    /** @var list<array{event: string, channel: string|null, data: mixed}> */
    private array $received = [];

    private bool $closed = false;

    /** @param  array<string, string>  $headers */
    public function __construct(array $headers = [])
    {
        $this->stream = stream_socket_client('tcp://127.0.0.1:'.ReverbServer::$port, $code, $message, 5) ?: throw new RuntimeException("No connection: {$message}");
        stream_set_timeout($this->stream, 5);

        $key = base64_encode(random_bytes(16));
        $headers += [
            'Host' => '127.0.0.1:'.ReverbServer::$port, 'Connection' => 'Upgrade', 'Upgrade' => 'websocket',
            'Sec-WebSocket-Version' => '13', 'Sec-WebSocket-Key' => $key,
        ];
        $lines = array_map(fn (string $name, string $value): string => "{$name}: {$value}\r\n", array_keys($headers), $headers);
        fwrite($this->stream, 'GET /app/'.ReverbServer::KEY."?protocol=7 HTTP/1.1\r\n".implode('', $lines)."\r\n");

        $answer = '';
        while (! str_ends_with($answer, "\r\n\r\n")) {
            $byte = fread($this->stream, 1);
            if ($byte === false || $byte === '') {
                throw new RuntimeException('The handshake was not answered: '.$answer);
            }
            $answer .= $byte;
        }
        // The answer to the key is fixed by RFC 6455, section 4.2.2.
        $accept = base64_encode(sha1($key.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        if (! str_starts_with($answer, 'HTTP/1.1 101') || ! str_contains($answer, "Sec-WebSocket-Accept: {$accept}\r\n")) {
            throw new RuntimeException('The handshake was refused: '.$answer);
        }

        $this->frames = new MessageBuffer(
            new CloseFrameChecker,
            function (MessageInterface $message): void {
                $event = json_decode((string) $message, true, flags: JSON_THROW_ON_ERROR);
                $data = $event['data'] ?? null;
                $this->received[] = ['event' => $event['event'], 'channel' => $event['channel'] ?? null, 'data' => is_string($data) ? json_decode($data, true) : $data];
            },
            function (Frame $frame): void {
                $this->closed = $this->closed || $frame->getOpcode() === Frame::OP_CLOSE;
            },
            false,
        );
        $this->socketId = $this->next()['data']['socket_id'];
    }

    /** @param  array<string, mixed>  $message */
    public function send(array $message): void
    {
        fwrite($this->stream, (new Frame(json_encode($message, JSON_THROW_ON_ERROR)))->maskPayload()->getContents());
    }

    /** @param  array{auth: string, channel_data?: string}  $signature */
    public function subscribe(string $channel, array $signature): void
    {
        $this->send(['event' => 'pusher:subscribe', 'data' => ['channel' => $channel, ...$signature]]);
    }

    /**
     * The next event, waiting for it at most so many seconds.
     *
     * @return array{event: string, channel: string|null, data: mixed}
     */
    public function next(float $seconds = 5): array
    {
        $this->read($seconds, fn (): bool => $this->received !== []);

        return array_shift($this->received) ?? throw new RuntimeException('Nothing came.');
    }

    /**
     * Everything the server had sent by now: it answers in order, so what comes before the answer to a ping is all.
     *
     * @return list<array{event: string, channel: string|null, data: mixed}>
     */
    public function rest(): array
    {
        $this->send(['event' => 'pusher:ping']);
        $events = [];
        while (($event = $this->next())['event'] !== 'pusher:pong') {
            $events[] = $event;
        }

        return $events;
    }

    /** Whether the server ends the connection within so many seconds. */
    public function isClosed(float $seconds = 5): bool
    {
        $this->read($seconds, fn (): bool => $this->closed);

        return $this->closed;
    }

    /** @param  callable(): bool  $enough */
    private function read(float $seconds, callable $enough): void
    {
        $until = microtime(true) + $seconds;
        while (! $enough() && ! $this->closed && ($left = $until - microtime(true)) > 0) {
            $read = [$this->stream];
            $none = null;
            if (stream_select($read, $none, $none, (int) $left, (int) (fmod($left, 1) * 1_000_000)) === 0) {
                return;
            }
            $bytes = fread($this->stream, 8192);
            if ($bytes === '' || $bytes === false) {
                $this->closed = feof($this->stream);
            } else {
                $this->frames->onData($bytes);
            }
        }
    }
}
