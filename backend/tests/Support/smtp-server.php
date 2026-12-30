<?php

// A small mail server for tests (MailServer starts it): takes every email and appends it to a file as a line of JSON.
// Usage: php smtp-server.php <port> <file> [silent]. With "silent" it never answers once it has an email, as one that dies
// just then.

$arguments = $_SERVER['argv'];
[, $port, $file] = $arguments;
$silent = ($arguments[3] ?? '') === 'silent';
$server = stream_socket_server("tcp://127.0.0.1:{$port}", $code, $message) ?: exit("{$message}\n");
$clients = $state = [];

while (true) {
    $ready = [$server, ...array_values($clients)];
    $none = null;
    if (stream_select($ready, $none, $none, null) === false) {
        exit(1);
    }
    foreach ($ready as $socket) {
        if ($socket === $server) {
            if ($client = @stream_socket_accept($server, 0)) {
                stream_set_blocking($client, false);
                $clients[(int) $client] = $client;
                $state[(int) $client] = ['in' => '', 'data' => false, 'to' => []];
                fwrite($client, "220 test\r\n");
            }

            continue;
        }
        $id = (int) $socket;
        $read = @fread($socket, 65536);
        if ($read === false || ($read === '' && feof($socket))) {
            fclose($socket);
            unset($clients[$id], $state[$id]);

            continue;
        }
        $state[$id]['in'] .= $read;
        while (true) {
            $end = $state[$id]['data'] ? "\r\n.\r\n" : "\r\n";
            $at = strpos($state[$id]['in'], $end);
            if ($at === false) {
                break;
            }
            $line = substr($state[$id]['in'], 0, $at);
            $state[$id]['in'] = substr($state[$id]['in'], $at + strlen($end));
            if ($state[$id]['data']) {
                file_put_contents($file, json_encode(['to' => $state[$id]['to'], 'raw' => base64_encode($line)])."\n", FILE_APPEND | LOCK_EX);
                $state[$id]['data'] = false;
                $state[$id]['to'] = [];
                if (! $silent) {
                    fwrite($socket, "250 taken\r\n");
                }

                continue;
            }
            $command = strtoupper(substr($line, 0, 4));
            if ($command === 'RCPT') {
                $state[$id]['to'][] = preg_match('/<([^>]*)>/', $line, $found) === 1 ? $found[1] : $line;
            }
            $state[$id]['data'] = $command === 'DATA';
            fwrite($socket, match ($command) {
                'DATA' => "354 go on\r\n", 'QUIT' => "221 bye\r\n", default => "250 ok\r\n",
            });
        }
    }
}
