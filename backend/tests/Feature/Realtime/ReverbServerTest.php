<?php

use Illuminate\Broadcasting\BroadcastException;
use Illuminate\Support\Facades\Broadcast;
use Tests\Support\ReverbServer;
use Tests\Support\WebSocketClient;

// Task P3-09, step 9.1: the WebSocket server with the configuration of this project, a real one in a process of its own.

beforeAll(fn () => ReverbServer::start());
afterAll(fn () => ReverbServer::stop());
beforeEach(fn () => ReverbServer::connect());

/** @return array{auth: string, channel_data?: string} */
function signChannel(string $channel, WebSocketClient $client, ?string $data = null, string $secret = ReverbServer::SECRET): array
{
    $signature = ['auth' => ReverbServer::KEY.':'.hash_hmac('sha256', implode(':', array_filter([$client->socketId, $channel, $data])), $secret)];

    return $data === null ? $signature : [...$signature, 'channel_data' => $data];
}

function joined(string $channel, ?string $data = null): WebSocketClient
{
    $client = new WebSocketClient;
    $client->subscribe($channel, signChannel($channel, $client, $data));
    expect($client->next())->toMatchArray(['event' => 'pusher_internal:subscription_succeeded', 'channel' => $channel]);

    return $client;
}

it('delivers what the backend publishes to who is on the channel, and to nobody else', function () {
    $here = joined('private-a');
    $elsewhere = joined('private-b');

    Broadcast::connection('reverb')->broadcast(['private-a'], 'changed', ['id' => 'x']);

    expect($here->next())->toBe(['event' => 'changed', 'channel' => 'private-a', 'data' => ['id' => 'x']])
        ->and($here->rest())->toBe([])
        ->and($elsewhere->rest())->toBe([]);
})->group('realtime', 'sec');

it('refuses a channel without a signature made for it, for this connection and with the secret', function (Closure $signature) {
    $client = new WebSocketClient;
    $client->subscribe('private-a', $signature($client));

    expect($client->next())->toMatchArray(['event' => 'pusher:error', 'data' => ['code' => 4009, 'message' => 'Connection is unauthorized']]);

    Broadcast::connection('reverb')->broadcast(['private-a'], 'changed', []);
    expect($client->rest())->toBe([]);
})->with([
    'none' => [fn () => ['auth' => '']],
    'of another channel' => [fn (WebSocketClient $client) => signChannel('private-b', $client)],
    'of another connection' => [fn () => signChannel('private-a', new WebSocketClient)],
    'with another secret' => [fn (WebSocketClient $client) => signChannel('private-a', $client, secret: 'guess')],
    'with other data than was signed' => [fn (WebSocketClient $client) => ['channel_data' => '{"user_id":"b"}'] + signChannel('private-a', $client, '{"user_id":"a"}')],
])->group('realtime', 'sec');

it('passes on nothing a client sends', function () {
    $listener = joined('private-a');
    $sender = joined('private-a');

    $sender->send(['event' => 'client-changed', 'channel' => 'private-a', 'data' => ['id' => 'forged']]);

    expect($sender->next())->toMatchArray(['event' => 'pusher:error', 'data' => ['code' => 4301, 'message' => 'The app does not have client messaging enabled.']])
        ->and($listener->rest())->toBe([]);
})->group('realtime', 'sec');

it('refuses a publisher who does not know the secret', function () {
    $listener = joined('private-a');
    config(['broadcasting.connections.reverb.secret' => 'guess']);
    Broadcast::purge('reverb');

    expect(fn () => Broadcast::connection('reverb')->broadcast(['private-a'], 'changed', []))->toThrow(BroadcastException::class)
        ->and($listener->rest())->toBe([]);
})->group('realtime', 'sec');

// What step 9.3 stands on: only a private channel signed together with a user_id makes the connection one of that user.
it('ends the connections of a user by the user_id signed into a private channel', function () {
    $theirs = joined('private-a', '{"user_id":"u1"}');
    $another = joined('private-a', '{"user_id":"u2"}');
    $unnamed = joined('private-a');

    Broadcast::connection('reverb')->getPusher()->terminateUserConnections('u1');

    expect($theirs->isClosed())->toBeTrue()
        ->and($another->rest())->toBe([])
        ->and($unnamed->rest())->toBe([]);
})->group('realtime', 'sec');

it('takes a connection from any origin, as a phone has none', function () {
    expect((new WebSocketClient(['Origin' => 'https://elsewhere.example']))->socketId)->toMatch('/^\d+\.\d+$/')
        ->and((new WebSocketClient)->socketId)->toMatch('/^\d+\.\d+$/');
})->group('realtime');

// APP_ENV is local as Laravel tells nobody of a command that starts while testing, which is how the check gets its turn.
it('does not start with a secret that is missing or can be guessed', function (string $secret) {
    $server = ReverbServer::command(['REVERB_APP_SECRET' => $secret, 'APP_ENV' => 'local']);
    $server->setTimeout(20);

    expect($server->run())->not->toBe(0)
        ->and($server->getOutput().$server->getErrorOutput())->toContain('REVERB_APP_SECRET is missing or shorter than 32 characters');
})->with(['missing' => '', 'short' => str_repeat('a', 31)])->group('realtime', 'sec');

it('does not publish without a secret either', function () {
    config(['broadcasting.connections.reverb.secret' => null]);
    Broadcast::purge('reverb');

    expect(fn () => Broadcast::connection('reverb'))->toThrow(RuntimeException::class, 'must be of type string, null given');
})->group('realtime', 'sec');
