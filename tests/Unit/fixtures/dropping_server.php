<?php

declare(strict_types=1);

// A server for CurlTransportReuseTest that answers a GET and keeps the connection open, and that reads
// a POST and closes the connection without a word, as a server does when it dies half-way through
// an order. Every request it reads goes to the log file as "connection number, method", before
// anything is answered or closed.
//
// It serves every open connection at once: a connection kept open from a GET must not hold up a
// request that comes on a new one.
//
// Usage: php dropping_server.php <log file>
// Prints the port it listens on as its first line of output.

$log = (string) ($argv[1] ?? '');

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(STDERR, $error . "\n");
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
fwrite(STDOUT, substr($name, (int) strrpos($name, ':') + 1) . "\n");
fflush(STDOUT);

$number = 0;
/** @var array<int, array{stream: resource, number: int, buffer: string}> $connections */
$connections = [];

while (true) {
    $read = [$server];
    foreach ($connections as $connection) {
        $read[] = $connection['stream'];
    }
    $write = null;
    $except = null;
    // Nothing for 30 seconds: the test is over or gone.
    if (stream_select($read, $write, $except, 30) < 1) {
        break;
    }

    foreach ($read as $stream) {
        if ($stream === $server) {
            $accepted = @stream_socket_accept($server, 0);
            if ($accepted !== false) {
                $connections[(int) $accepted] = ['stream' => $accepted, 'number' => ++$number, 'buffer' => ''];
            }
            continue;
        }

        $id = (int) $stream;
        $chunk = fread($stream, 8192);
        if ($chunk === false || $chunk === '') {
            fclose($stream);
            unset($connections[$id]);
            continue;
        }
        $buffer = $connections[$id]['buffer'] . $chunk;
        $connectionNumber = $connections[$id]['number'];

        while (($end = strpos($buffer, "\r\n\r\n")) !== false) {
            $head = substr($buffer, 0, $end);
            $buffer = substr($buffer, $end + 4);

            $method = strtok($head, ' ');
            file_put_contents($log, $connectionNumber . ' ' . $method . "\n", FILE_APPEND);

            if ($method !== 'GET') {
                fclose($stream);
                unset($connections[$id]);
                continue 2;
            }

            $body = '{"ack":"success"}';
            fwrite($stream, "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: keep-alive\r\n\r\n" . $body);
        }
        $connections[$id] = ['stream' => $stream, 'number' => $connectionNumber, 'buffer' => $buffer];
    }
}
