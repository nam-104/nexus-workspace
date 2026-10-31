<?php

// Used by scripts/check-env.ps1: php scripts/pg-check.php <port> <dbname> <user>
// The password comes from the PGPASSWORD environment variable, never from the command line.
[, $port, $db, $user] = $argv + [null, null, null, null];

$pass = getenv('PGPASSWORD');

if ($pass === false) {
    fwrite(STDERR, 'Missing PGPASSWORD environment variable');
    exit(1);
}

try {
    $pdo = new PDO("pgsql:host=127.0.0.1;port={$port};dbname={$db}", $user, $pass);
    echo $pdo->query('select version()')->fetchColumn();
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage());
    exit(1);
}
