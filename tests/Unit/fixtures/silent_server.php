<?php

declare(strict_types=1);

// A server for CurlTransportTest that takes one connection, prints what it was sent and never
// answers. It gives up by itself after a few seconds: a transport whose time limit is broken then
// gets a closed connection and fails its test, instead of waiting for ever.
//
// Prints the port it listens on as its first line of output, then the first bytes of the request.

$server = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
if ($server === false) {
    fwrite(STDERR, $error . "\n");
    exit(1);
}
$name = (string) stream_socket_get_name($server, false);
fwrite(STDOUT, substr($name, (int) strrpos($name, ':') + 1) . "\n");
fflush(STDOUT);

$connection = stream_socket_accept($server, 10);
if ($connection !== false) {
    fwrite(STDOUT, (string) fread($connection, 200));
    fflush(STDOUT);
    sleep(3);
}
