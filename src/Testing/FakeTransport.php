<?php

declare(strict_types=1);

namespace Esimba\Sdk\Testing;

use Esimba\Sdk\Http\Request;
use Esimba\Sdk\Http\Response;
use Esimba\Sdk\Http\Transport;

/**
 * A transport for tests: answers with what was queued and remembers what was sent. No network.
 *
 *     $transport = (new FakeTransport())->push(FakeTransport::json(['ack' => 'success']));
 *     $esimba = Esimba::fake($transport);
 */
final class FakeTransport implements Transport
{
    /** @var list<Response|\Throwable> */
    private array $replies = [];

    /** @var list<Request> */
    private array $requests = [];

    /** @var list<float> */
    private array $timeouts = [];

    /** Queues answers in the order the requests will come; a Throwable is thrown instead of answered. */
    public function push(Response|\Throwable ...$replies): self
    {
        foreach ($replies as $reply) {
            $this->replies[] = $reply;
        }

        return $this;
    }

    /**
     * A JSON answer.
     *
     * @param array<array-key, mixed> $body
     * @param array<string, string>   $headers
     */
    public static function json(array $body, int $status = 200, array $headers = []): Response
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json'] + $headers,
            json_encode($body, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        );
    }

    /**
     * Everything that was sent, in order.
     *
     * @return list<Request>
     */
    public function requests(): array
    {
        return $this->requests;
    }

    /**
     * The timeout each request was sent with, in the same order as requests().
     *
     * @return list<float>
     */
    public function timeouts(): array
    {
        return $this->timeouts;
    }

    public function send(#[\SensitiveParameter] Request $request, float $timeout): Response
    {
        $this->requests[] = $request;
        $this->timeouts[] = $timeout;

        $reply = array_shift($this->replies);
        if ($reply === null) {
            throw new NoAnswerQueuedException(sprintf('FakeTransport has no answer queued for %s %s', $request->method, $request->url));
        }
        if ($reply instanceof \Throwable) {
            throw $reply;
        }

        return $reply;
    }
}
