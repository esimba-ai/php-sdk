<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Exception\TransportException;
use Esimba\Sdk\Http\CurlTransport;
use Esimba\Sdk\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * Talks to PHP's built-in web server started on this machine for the time of the test.
 */
final class CurlTransportTest extends TestCase
{
    /** @var resource|null */
    private static $server = null;

    private static string $base = '';

    public static function setUpBeforeClass(): void
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = stream_socket_get_name($socket, false);
        self::assertNotFalse($name);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        fclose($socket);

        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, __DIR__ . '/fixtures/server.php'],
            [['pipe', 'r'], ['file', (string) tempnam(sys_get_temp_dir(), 'sdk'), 'w'], ['file', (string) tempnam(sys_get_temp_dir(), 'sdk'), 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        self::$server = $process;
        self::$base = 'http://127.0.0.1:' . $port;

        for ($i = 0; $i < 50; $i++) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
            if ($probe !== false) {
                fclose($probe);

                return;
            }
            usleep(100_000);
        }
        self::fail('The local test server did not start');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$server !== null) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $body): array
    {
        $decoded = json_decode($body, true);
        self::assertIsArray($decoded);

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    public function testSendsMethodHeadersAndBodyAndReadsTheAnswer(): void
    {
        $response = (new CurlTransport())->send(
            new Request('POST', self::$base . '/echo?page=2', ['apiKey' => 'k-1', 'Accept' => 'application/json', 'Content-Type' => 'application/json'], '{"a":1}'),
            5.0,
        );

        self::assertSame(200, $response->status);
        self::assertSame('req-from-server', $response->header('X-Request-Id'));
        $seen = self::decode($response->body);
        self::assertSame('POST', $seen['method']);
        self::assertSame('/echo?page=2', $seen['uri']);
        self::assertSame('{"a":1}', $seen['body']);
        self::assertIsArray($seen['headers']);
        self::assertSame('k-1', $seen['headers']['apikey'] ?? null);
    }

    public function testPutWithoutBodyAndGetWork(): void
    {
        $transport = new CurlTransport();

        self::assertSame('PUT', self::decode($transport->send(new Request('PUT', self::$base . '/echo'), 5.0)->body)['method']);
        self::assertSame('GET', self::decode($transport->send(new Request('GET', self::$base . '/echo'), 5.0)->body)['method']);
    }

    public function testErrorStatusIsAnAnswerNotAFailure(): void
    {
        self::assertSame(418, (new CurlTransport())->send(new Request('GET', self::$base . '/teapot'), 5.0)->status);
    }

    public function testRedirectsAreNotFollowed(): void
    {
        $response = (new CurlTransport())->send(new Request('GET', self::$base . '/redirect'), 5.0);

        self::assertSame(302, $response->status);
        self::assertSame('/echo', $response->header('Location'));
    }

    public function testTimeoutIsAFailureThatMayBeRepeated(): void
    {
        // A listener of its own that takes the connection, says what it was sent and never answers.
        // It closes after three seconds, so a transport that lost its time limit fails here by the
        // clock instead of waiting for ever.
        $errors = (string) tempnam(sys_get_temp_dir(), 'sdk');
        $listener = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/silent_server.php'],
            [['pipe', 'r'], ['pipe', 'w'], ['file', $errors, 'w']],
            $pipes,
        );
        self::assertIsResource($listener);

        try {
            $port = (int) fgets($pipes[1]);
            self::assertGreaterThan(0, $port, 'The silent listener did not start: ' . (string) file_get_contents($errors));

            $started = microtime(true);
            try {
                (new CurlTransport())->send(new Request('GET', 'http://127.0.0.1:' . $port . '/lines?token=secret'), 0.3);
                self::fail('Expected a TransportException');
            } catch (TransportException $e) {
                self::assertTrue($e->isRetryable());
                // The request was sent and nobody knows what the server did with it.
                self::assertFalse($e->certainlyNotPerformed());
                self::assertLessThan(2.5, microtime(true) - $started, 'The time limit of the request was not kept');
                self::assertStringNotContainsString('secret', $e->getMessage());
                // It did leave: the listener read what curl sent.
                self::assertStringStartsWith('GET /lines?token=secret ', (string) fread($pipes[1], 200));
            }
        } finally {
            proc_terminate($listener);
            proc_close($listener);
            unlink($errors);
        }
    }

    public function testNoServerIsAFailureThatMayBeRepeated(): void
    {
        try {
            // Nothing can listen on port 0, and a connection to it is refused at once on every
            // system: a port that is merely closed takes Windows two seconds to refuse.
            (new CurlTransport())->send(new Request('GET', 'http://127.0.0.1:0/'), 10.0);
            self::fail('Expected a TransportException');
        } catch (TransportException $e) {
            self::assertTrue($e->isRetryable());
            self::assertTrue($e->certainlyNotPerformed());
        }
    }

    public function testTheListOfFailuresThatComeBeforeSendingDoesNotChangeUnnoticed(): void
    {
        $list = (new \ReflectionClassConstant(CurlTransport::class, 'ERRORS_BEFORE_SENDING'))->getValue();

        self::assertEqualsCanonicalizing(
            [CURLE_COULDNT_RESOLVE_PROXY, CURLE_COULDNT_RESOLVE_HOST, CURLE_COULDNT_CONNECT],
            $list,
            'A failure added here promises that curl gives it only before a byte of the request is sent: after it a call that charges is sent again',
        );
    }

    public function testOneTransportSendsRequestAfterRequestWithoutMixingThem(): void
    {
        $transport = new CurlTransport();

        $first = self::decode($transport->send(new Request('POST', self::$base . '/echo?n=1', ['X-Mark' => 'one', 'Content-Type' => 'application/json'], '{"n":1}'), 5.0)->body);
        $second = self::decode($transport->send(new Request('GET', self::$base . '/echo?n=2'), 5.0)->body);

        self::assertSame('{"n":1}', $first['body']);
        self::assertSame('GET', $second['method']);
        self::assertSame('/echo?n=2', $second['uri']);
        // Nothing of the first request is left in the second: no body, no header.
        self::assertSame('', $second['body']);
        self::assertIsArray($second['headers']);
        self::assertArrayNotHasKey('x-mark', $second['headers']);
        self::assertArrayNotHasKey('content-type', $second['headers']);
    }

    public function testALargeBodyIsSentWithoutAskingTheServerFirst(): void
    {
        $body = (string) json_encode(['notes' => str_repeat('n', 4000)]);

        $seen = self::decode((new CurlTransport())->send(new Request('POST', self::$base . '/echo', ['Content-Type' => 'application/json'], $body), 5.0)->body);

        self::assertSame($body, $seen['body']);
        self::assertIsArray($seen['headers']);
        self::assertArrayNotHasKey('expect', $seen['headers']);
    }

    public function testACompressedAnswerIsUnpacked(): void
    {
        $info = curl_version();
        if (! is_array($info) || ! is_string($info['libz_version'] ?? null) || $info['libz_version'] === '') {
            self::markTestSkipped('This curl build cannot unpack gzip');
        }

        $response = (new CurlTransport())->send(new Request('GET', self::$base . '/gzip'), 5.0);

        $seen = self::decode($response->body);
        self::assertSame(str_repeat('a', 5000), $seen['packed']);
        self::assertIsString($seen['asked']);
        self::assertStringContainsString('gzip', $seen['asked']);
    }
}
