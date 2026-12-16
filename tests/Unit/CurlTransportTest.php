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
        $started = microtime(true);
        try {
            (new CurlTransport())->send(new Request('GET', self::$base . '/slow?token=secret'), 0.5);
            self::fail('Expected a TransportException');
        } catch (TransportException $e) {
            self::assertTrue($e->isRetryable());
            self::assertLessThan(2.5, microtime(true) - $started);
            self::assertStringNotContainsString('secret', $e->getMessage());
        }
    }

    public function testNoServerIsAFailureThatMayBeRepeated(): void
    {
        try {
            (new CurlTransport())->send(new Request('GET', 'http://127.0.0.1:1/'), 2.0);
            self::fail('Expected a TransportException');
        } catch (TransportException $e) {
            self::assertTrue($e->isRetryable());
        }
    }
}
