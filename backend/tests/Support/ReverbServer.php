<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Broadcast;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * A real Reverb server for a test, in a process of its own on a free port, with the configuration of the application. The
 * "reverb" broadcast connection of the test is pointed at it.
 */
final class ReverbServer
{
    public const string KEY = 'test-key';

    public const string SECRET = 'test-only-reverb-secret-not-a-real-one';

    private static ?Process $process = null;

    public static int $port = 0;

    public static function start(): void
    {
        self::$port = self::freePort();
        self::$process = self::command(['REVERB_APP_SECRET' => self::SECRET]);
        self::$process->start();

        $until = microtime(true) + 20;
        while (! self::answers()) {
            if (! self::$process->isRunning() || microtime(true) > $until) {
                $said = self::$process->getOutput().self::$process->getErrorOutput();
                self::stop();
                throw new RuntimeException('Reverb did not start: '.$said);
            }
            usleep(50_000);
        }
    }

    public static function stop(): void
    {
        self::$process?->stop(2);
        self::$process = null;
    }

    /** Points the broadcaster of the application under test, which is new for every test, at the server. */
    public static function connect(): void
    {
        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => self::KEY,
            'broadcasting.connections.reverb.secret' => self::SECRET,
            'broadcasting.connections.reverb.app_id' => 'test',
            'broadcasting.connections.reverb.options' => ['host' => '127.0.0.1', 'port' => self::$port, 'scheme' => 'http', 'useTLS' => false],
        ]);
        Broadcast::purge('reverb');
    }

    /**
     * reverb:start, not started yet.
     *
     * @param  array<string, string>  $env
     */
    public static function command(array $env): Process
    {
        return new Process([PHP_BINARY, 'artisan', 'reverb:start'], dirname(__DIR__, 2), [
            'APP_ENV' => 'testing', 'CACHE_STORE' => 'array', 'LOG_CHANNEL' => 'null',
            'REVERB_SERVER_HOST' => '127.0.0.1', 'REVERB_SERVER_PORT' => (string) self::$port,
            'REVERB_APP_ID' => 'test', 'REVERB_APP_KEY' => self::KEY, ...$env,
        ], timeout: null);
    }

    private static function answers(): bool
    {
        $socket = @stream_socket_client('tcp://127.0.0.1:'.self::$port, $code, $message, 0.2);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0') ?: throw new RuntimeException('No free port.');
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);

        return $port;
    }
}
