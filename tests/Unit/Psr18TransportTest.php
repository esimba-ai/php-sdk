<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Exception\TransportException;
use Esimba\Sdk\Http\Psr18Transport;
use Esimba\Sdk\Http\Request;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response as PsrResponse;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class Psr18TransportTest extends TestCase
{
    public function testRequestAndResponseAreCarriedOver(): void
    {
        $client = new class () implements ClientInterface {
            public ?RequestInterface $seen = null;

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->seen = $request;

                return new PsrResponse(201, ['X-Request-Id' => 'req-7', 'Set-Cookie' => ['a=1', 'b=2']], '{"ok":true}');
            }
        };
        $factory = new Psr17Factory();

        $response = (new Psr18Transport($client, $factory, $factory))->send(
            new Request('POST', 'https://a.test/api/v2/line/create?x=1', ['apiKey' => 'k', 'Idempotency-Key' => 'abc'], '{"bundle_id":5}'),
            30.0,
        );

        self::assertNotNull($client->seen);
        self::assertSame('POST', $client->seen->getMethod());
        self::assertSame('https://a.test/api/v2/line/create?x=1', (string) $client->seen->getUri());
        self::assertSame('k', $client->seen->getHeaderLine('apiKey'));
        self::assertSame('abc', $client->seen->getHeaderLine('Idempotency-Key'));
        self::assertSame('{"bundle_id":5}', (string) $client->seen->getBody());

        self::assertSame(201, $response->status);
        self::assertSame('req-7', $response->header('x-request-id'));
        self::assertSame('a=1, b=2', $response->header('Set-Cookie'));
        self::assertSame('{"ok":true}', $response->body);
    }

    public function testNetworkFailureMayBeRepeatedOtherClientFailuresMayNot(): void
    {
        $factory = new Psr17Factory();
        $request = new Request('GET', 'https://a.test/api/v2/lines?secret=1');

        $network = new class ($factory->createRequest('GET', 'https://a.test')) extends \RuntimeException implements NetworkExceptionInterface {
            public function __construct(private readonly RequestInterface $request)
            {
                parent::__construct('connection reset');
            }

            public function getRequest(): RequestInterface
            {
                return $this->request;
            }
        };
        $other = new class ('malformed request') extends \RuntimeException implements ClientExceptionInterface {
        };

        // A client that quotes the whole address in its words, as common ones do.
        $foreign = new \LogicException('cURL error 28: Operation timed out (see https://curl.test/errors) for https://a.test/api/v2/lines?secret=1');

        foreach ([[$network, true], [$other, false], [$foreign, false]] as [$failure, $retryable]) {
            $client = new class ($failure) implements ClientInterface {
                public function __construct(private readonly \Throwable $failure)
                {
                }

                public function sendRequest(RequestInterface $request): ResponseInterface
                {
                    throw $this->failure;
                }
            };

            try {
                (new Psr18Transport($client, $factory, $factory))->send($request, 30.0);
                self::fail('Expected a TransportException');
            } catch (TransportException $e) {
                self::assertSame($retryable, $e->isRetryable());
                self::assertSame($failure, $e->getPrevious());
                self::assertStringNotContainsString('secret', $e->getMessage());
                self::assertStringStartsWith('GET https://a.test/api/v2/lines failed: ', $e->getMessage());
            }
        }
    }
}
