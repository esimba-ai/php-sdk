<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Exception\TransportException;
use Esimba\Sdk\Http\CurlTransport;
use Esimba\Sdk\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * What happens to the connection a transport keeps between requests. Talks to a small server
 * started for the test that answers a GET and drops a POST without an answer.
 */
final class CurlTransportReuseTest extends TestCase
{
    /** @var resource|null */
    private $server = null;

    private string $base = '';

    private string $log = '';

    private string $errors = '';

    protected function setUp(): void
    {
        $this->log = (string) tempnam(sys_get_temp_dir(), 'sdk');
        $this->errors = (string) tempnam(sys_get_temp_dir(), 'sdk');
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/fixtures/dropping_server.php', $this->log],
            [['pipe', 'r'], ['pipe', 'w'], ['file', $this->errors, 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        $this->server = $process;

        // The server prints its port once it listens: no race for the port and no blind wait.
        $port = (int) fgets($pipes[1]);
        self::assertGreaterThan(0, $port, 'The test server did not start: ' . (string) file_get_contents($this->errors));
        $this->base = 'http://127.0.0.1:' . $port;
    }

    protected function tearDown(): void
    {
        if ($this->server !== null) {
            proc_terminate($this->server);
            proc_close($this->server);
            $this->server = null;
        }
        foreach ([$this->log, $this->errors] as $file) {
            if ($file !== '' && is_file($file)) {
                unlink($file);
            }
        }
    }

    /**
     * @return list<string>
     */
    private function seenByTheServer(): array
    {
        $lines = file($this->log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        return $lines === false ? [] : $lines;
    }

    public function testReadsShareOneConnection(): void
    {
        $transport = new CurlTransport();

        $transport->send(new Request('GET', $this->base . '/account_balance'), 5.0);
        $transport->send(new Request('GET', $this->base . '/bundles'), 5.0);

        self::assertSame(['1 GET', '1 GET'], $this->seenByTheServer());
    }

    public function testAWriteThatGetsNoAnswerIsSentOnce(): void
    {
        $transport = new CurlTransport();
        $transport->send(new Request('GET', $this->base . '/account_balance'), 5.0);

        try {
            // On the connection kept from the GET curl would send this again by itself when the
            // connection dies without an answer: an order placed twice behind the caller's back.
            $transport->send(new Request('POST', $this->base . '/line/create', ['Content-Type' => 'application/json'], '{"bundle_id":5}'), 5.0);
            self::fail('Expected a TransportException');
        } catch (TransportException $e) {
            self::assertFalse($e->certainlyNotPerformed());
        }

        $seen = $this->seenByTheServer();
        self::assertSame(['POST'], array_values(array_filter(array_map(static fn (string $line): string => substr($line, (int) strpos($line, ' ') + 1), $seen), static fn (string $method): bool => $method !== 'GET')));
        self::assertSame(['1 GET', '2 POST'], $seen);
    }
}
