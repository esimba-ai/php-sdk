<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Exception\TransportCause;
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
                // A client does not say how far the request got, so none of its failures is "never sent":
                // a call that charges is not sent again after one.
                self::assertFalse($e->certainlyNotPerformed());
                self::assertStringNotContainsString('secret', $e->getMessage());
                self::assertStringStartsWith('GET https://a.test/api/v2/lines failed: ', $e->getMessage());

                // The cause is what the client threw, as text: its class and its words, the query string cut.
                $cause = $e->getPrevious();
                self::assertInstanceOf(TransportCause::class, $cause);
                self::assertStringNotContainsString('secret', $cause->getMessage());
                self::assertStringContainsString(explode('?', $failure->getMessage())[0], $cause->getMessage());
            }
        }
    }

    public function testWhatTheClientThrewIsKeptAsTextSoThatNoDumpOfTheFailureShowsTheKeys(): void
    {
        $factory = new Psr17Factory();
        $request = new Request('GET', 'https://a.test/api/v2/lines?common_filter=8910', ['apiKey' => 'SECRET-API-KEY', 'accessToken' => 'SECRET-ACCESS-TOKEN']);

        // By PSR-18 a client's exception gives out the request it failed on, with the headers the SDK set.
        $holdsTheRequest = new class () implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new class ($request) extends \RuntimeException implements NetworkExceptionInterface {
                    public function __construct(private readonly RequestInterface $request)
                    {
                        parent::__construct('cURL error 7: Failed to connect to ' . $request->getUri());
                    }

                    public function getRequest(): RequestInterface
                    {
                        return $this->request;
                    }
                };
            }
        };
        // Another client's exception holds nothing, but its stack trace has the request as an argument.
        $holdsNothing = new class () implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new \RuntimeException('plain failure', 7, new \LogicException('the first cause'));
            }
        };

        // Arguments kept in stack traces, as on a developer's machine: the setting that shows the most.
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        try {
            foreach (['RuntimeException@anonymous' => $holdsTheRequest, 'RuntimeException' => $holdsNothing] as $thrownClass => $client) {
                try {
                    (new Psr18Transport($client, $factory, $factory))->send($request, 30.0);
                    self::fail('Expected a TransportException');
                } catch (TransportException $e) {
                    $cause = $e->getPrevious();

                    foreach ([print_r($e, true), (string) $e] as $printed) {
                        self::assertStringNotContainsString('SECRET-API-KEY', $printed);
                        self::assertStringNotContainsString('SECRET-ACCESS-TOKEN', $printed);
                    }
                    // The client's own exception is not there to be asked for its request.
                    self::assertNotInstanceOf(ClientExceptionInterface::class, $cause);
                    self::assertInstanceOf(TransportCause::class, $cause);
                    self::assertSame($thrownClass, $cause->thrownClass());
                    self::assertStringStartsWith($thrownClass . ': ', $cause->getMessage());
                    self::assertStringNotContainsString('common_filter', $cause->getMessage());
                    // Where it was thrown, without the arguments of the calls.
                    self::assertStringContainsString('sendRequest()', $cause->thrownTrace());
                    self::assertStringNotContainsString('SECRET', $cause->thrownTrace());
                }
            }

            // The cause of the cause is kept the same way.
            self::assertInstanceOf(TransportCause::class, $cause->getPrevious());
            self::assertSame('LogicException', $cause->getPrevious()->thrownClass());
            self::assertSame('LogicException: the first cause', $cause->getPrevious()->getMessage());
            self::assertSame(7, $cause->getCode());
        } finally {
            if ($ignoreArgs !== false) {
                ini_set('zend.exception_ignore_args', $ignoreArgs);
            }
        }
    }
}
