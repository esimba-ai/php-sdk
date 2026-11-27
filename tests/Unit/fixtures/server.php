<?php

declare(strict_types=1);

// Router for PHP's built-in server, used by CurlTransportTest.
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url(is_string($uri) ? $uri : '/', PHP_URL_PATH);

if ($path === '/slow') {
    sleep(3);
}
if ($path === '/gzip') {
    header('Content-Type: application/json');
    header('Content-Encoding: gzip');
    echo gzencode((string) json_encode(['packed' => str_repeat('a', 5000), 'asked' => $_SERVER['HTTP_ACCEPT_ENCODING'] ?? '']));

    return;
}
if ($path === '/redirect') {
    header('Location: /echo', true, 302);

    return;
}

header('Content-Type: application/json');
header('X-Request-Id: req-from-server');
http_response_code($path === '/teapot' ? 418 : 200);
echo json_encode([
    'method'  => $_SERVER['REQUEST_METHOD'] ?? '',
    'uri'     => $_SERVER['REQUEST_URI'] ?? '',
    'headers' => array_change_key_case(getallheaders(), CASE_LOWER),
    'body'    => file_get_contents('php://input'),
]);
