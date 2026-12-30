<?php

namespace Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

/** A real mail server for a test (smtp-server.php), in a process of its own on a free port, for workers that are processes too. */
final class MailServer
{
    private ?Process $process = null;

    public readonly int $port;

    private readonly string $file;

    public function __construct()
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0') ?: throw new RuntimeException('No free port.');
        $this->port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        fclose($socket);
        $this->file = sys_get_temp_dir().DIRECTORY_SEPARATOR.'nexus-mail-'.bin2hex(random_bytes(6)).'.jsonl';
    }

    /** @param  bool  $silent  it takes an email and then never answers */
    public function start(bool $silent = false): void
    {
        $this->process = new Process([PHP_BINARY, __DIR__.'/smtp-server.php', (string) $this->port, $this->file, ...($silent ? ['silent'] : [])], timeout: null);
        $this->process->start();
        $until = microtime(true) + 10;
        while (($socket = @stream_socket_client("tcp://127.0.0.1:{$this->port}", $code, $message, 0.2)) === false) {
            if (! $this->process->isRunning() || microtime(true) > $until) {
                throw new RuntimeException('The mail server did not start: '.$this->process->getOutput().$this->process->getErrorOutput());
            }
            usleep(20_000);
        }
        fclose($socket);
    }

    public function stop(): void
    {
        $this->process?->stop(0);
        $this->process = null;
    }

    /** @return list<array{to: list<string>, raw: string}> every email it took, also before it was started again */
    public function taken(): array
    {
        $lines = is_file($this->file) ? file($this->file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];

        return array_map(function (string $line): array {
            /** @var array{to: list<string>, raw: string} $mail */
            $mail = json_decode($line, true, flags: JSON_THROW_ON_ERROR);

            return ['to' => $mail['to'], 'raw' => quoted_printable_decode((string) base64_decode($mail['raw'], true))];
        }, $lines ?: []);
    }

    public function forget(): void
    {
        $this->stop();
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }
}
