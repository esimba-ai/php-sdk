<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\ErrorCode;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Exception\OrderPendingException;
use Esimba\Sdk\Exception\TransportCause;
use Esimba\Sdk\Exception\TransportException;
use Esimba\Sdk\Exception\UnexpectedResponseException;
use Esimba\Sdk\Config;
use Esimba\Sdk\Http\Request;
use Esimba\Sdk\Http\Response;
use Esimba\Sdk\Http\Transport;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\LineOrder;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\Testing\FakeTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

/**
 * certainlyNotPerformed() is what a caller decides by whether to order again, so a wrong "true"
 * is a second charge. It is true for a short list only; everything else is unknown.
 */
final class CertainlyNotPerformedTest extends TestCase
{
    private const string REQUEST_ID = '0b1c2d3e-4f50-4a61-8b72-9c8d7e6f5a4b';

    #[DataProvider('failures')]
    public function testAnOrderThatFailed(Response|TransportException $answer, bool $certainlyNotPerformed): void
    {
        $transport = (new FakeTransport())->push($answer);

        try {
            Esimba::fake($transport)->orders()->create(LineOrder::forBundle(42, 1024));
            self::fail('Expected an EsimbaException');
        } catch (EsimbaException $e) {
            self::assertSame($certainlyNotPerformed, $e->certainlyNotPerformed(), $e::class . ': ' . $e->getMessage());
            self::assertNotNull($e->idempotencyKey());
        }
    }

    /**
     * @return iterable<string, array{Response|TransportException, bool}>
     */
    public static function failures(): iterable
    {
        yield 'never sent' => [TransportException::neverSent('no connection'), true];
        yield 'sent, no answer' => [TransportException::noAnswer('timeout', true), false];

        // Refused by the checks in front of the order.
        yield 'wrong keys' => [self::refusal(ErrorCode::UNAUTHENTICATED, 401), true];
        yield 'wrong keys, a server without codes' => [FakeTransport::json(['detail' => 'Invalid keys'], 401), true];
        yield 'the request limit' => [self::refusal(ErrorCode::RATE_LIMITED, 429), true];
        yield 'the other call orders this bundle' => [self::refusal(ErrorCode::ASYNC_ORDER_REQUIRED, 400), true];
        yield 'wrong keys, the code inside error_info' => [FakeTransport::json(['ack' => 'fail', 'error_info' => ['code' => ErrorCode::UNAUTHENTICATED, 'message' => 'No']], 401), true];
        yield 'the request limit, a server without codes' => [new Response(429), true];
        yield 'too many lines in one order' => [self::refusal(ErrorCode::ORDER_LIMIT_EXCEEDED, 400), true];
        yield 'the spending limit' => [self::refusal(ErrorCode::BILLING_PROTECTION_EXCEEDED, 403), true];

        // The server can give these after a card was charged, or they say nothing about the order.
        // The asynchronous order finds out that the bundle is ordered the other way after it has charged.
        yield 'the synchronous call orders this bundle' => [self::refusal(ErrorCode::SYNC_ORDER_REQUIRED, 400), false];
        yield 'a wrong parameter' => [self::refusal(ErrorCode::INVALID_PARAMETER, 400), false];
        yield 'a code from the list with a success status' => [self::refusal(ErrorCode::NOT_FOUND, 200), false];
        // This call did nothing, but the refusal says an earlier call with the key went through: the order is there.
        yield 'a key that already ordered, sent with another body' => [self::refusal(ErrorCode::IDEMPOTENCY_KEY_MISMATCH, 422), false];
        yield 'out of stock' => [self::refusal(ErrorCode::BUNDLE_OUT_OF_STOCK, 400), false];
        yield 'no such refill' => [self::refusal(ErrorCode::REFILL_NOT_AVAILABLE, 400), false];
        yield 'line blocked' => [self::refusal(ErrorCode::LINE_BLOCKED, 400), false];
        yield 'payment failed' => [self::refusal(ErrorCode::PAYMENT_FAILED, 400), false];
        yield 'a failure of the server answered as a 400' => [self::refusal(ErrorCode::INTERNAL_ERROR, 400), false];
        yield 'the first try is still running' => [self::refusal(ErrorCode::IDEMPOTENCY_CONFLICT, 409), false];
        yield 'a code this SDK does not know' => [self::refusal('something_new', 400), false];
        yield 'a refusal without a code' => [FakeTransport::json(['ack' => 'fail', 'reason' => 'No'], 400), false];
        yield 'a server failure' => [new Response(500), false];
        yield 'a server failure with a code from the list' => [self::refusal(ErrorCode::VALIDATION_FAILED, 500), false];
        yield 'a success that cannot be read' => [new Response(200, [], '<html>ok</html>'), false];
    }

    public function testTheListDoesNotChangeUnnoticed(): void
    {
        $list = (new \ReflectionClassConstant(\Esimba\Sdk\Exception\ApiException::class, 'REFUSED_BEFORE_ANYTHING_WAS_DONE'))->getValue();

        self::assertEqualsCanonicalizing(
            [
                ErrorCode::UNAUTHENTICATED, ErrorCode::FORBIDDEN, ErrorCode::ACCOUNT_SUSPENDED,
                ErrorCode::RATE_LIMITED, ErrorCode::IDEMPOTENCY_KEY_INVALID,
                ErrorCode::NOT_FOUND, ErrorCode::METHOD_NOT_ALLOWED, ErrorCode::VALIDATION_FAILED,
                ErrorCode::INVALID_COUNTRY_CODE, ErrorCode::ASYNC_ORDER_REQUIRED, ErrorCode::ORDER_LIMIT_EXCEEDED,
                ErrorCode::BUNDLE_TYPE_NOT_AVAILABLE, ErrorCode::BILLING_PROTECTION_EXCEEDED, ErrorCode::FIRST_TOP_UP_REQUIRED,
            ],
            $list,
            'A code added here promises that the server never answers it after a charge: check the server first',
        );
    }

    public function testAnAnswerThatCannotBeReadAndAnOrderStillPendingAreUnknown(): void
    {
        $transport = (new FakeTransport())->push(new Response(200, [], 'ok'));
        try {
            Esimba::fake($transport)->lines()->refill('8910300000005211234', amountMb: 1024);
            self::fail('Expected an UnexpectedResponseException');
        } catch (UnexpectedResponseException $e) {
            self::assertFalse($e->certainlyNotPerformed());
        }

        $transport = (new FakeTransport())->push(FakeTransport::json(['status' => 'processing']));
        try {
            Esimba::fake($transport)->orders()->waitUntilCompleted(self::REQUEST_ID, 1.0, 1.0);
            self::fail('Expected a OrderPendingException');
        } catch (OrderPendingException $e) {
            self::assertFalse($e->certainlyNotPerformed());
        }
    }

    public function testEveryCallThatChargesTakesAnAnswerWithoutAckForAnUnknownOutcome(): void
    {
        foreach ([
            'order'              => static fn (Esimba $esimba): mixed => $esimba->orders()->create(LineOrder::forBundle(42, 1024)),
            'asynchronous order' => static fn (Esimba $esimba): mixed => $esimba->orders()->createAsync(LineOrder::forBundle(77, refillDays: 7)),
            'refill'             => static fn (Esimba $esimba): mixed => $esimba->lines()->refill('8910300000005211234', 1024),
            'plan'               => static fn (Esimba $esimba): mixed => $esimba->lines()->addPlan('8910300000005211234', 42, 1024),
        ] as $call => $make) {
            $transport = (new FakeTransport())->push(FakeTransport::json([]));

            try {
                // Not the fake, which repeats nothing at all: here "one request" says the call was not sent again.
                $make(new Esimba(new Config('https://sdk.invalid/api/v2', 'fake-api-key', 'fake-access-token', retries: 2), $transport));
                self::fail($call . ': an empty answer passed for a call that went through');
            } catch (UnexpectedResponseException $e) {
                self::assertFalse($e->certainlyNotPerformed(), $call);
                self::assertNotNull($e->idempotencyKey(), $call);
                self::assertCount(1, $transport->requests(), $call);
            }
        }
    }

    public function testAJobRunAgainWithItsSavedKeySendsTheSameKey(): void
    {
        $key = Esimba::newIdempotencyKey();
        self::assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $key);
        self::assertNotSame($key, Esimba::newIdempotencyKey());

        $ordered = FakeTransport::json(['ack' => 'success', 'sim_card' => []]);
        $transport = (new FakeTransport())->push($ordered, $ordered, $ordered);
        $orders = Esimba::fake($transport)->orders();

        $orders->create(LineOrder::forBundle(42, 1024), new RequestOptions(idempotencyKey: $key));
        $orders->create(LineOrder::forBundle(42, 1024), new RequestOptions(idempotencyKey: $key));
        // Without a key of the caller's every call is a new order to the server.
        $orders->create(LineOrder::forBundle(42, 1024));

        $sent = array_map(static fn ($request): ?string => $request->header('Idempotency-Key'), $transport->requests());
        self::assertSame([$key, $key], [$sent[0], $sent[1]]);
        self::assertNotSame($key, $sent[2]);
    }

    public function testATransportOfTheCallersOwnThatThrowsSomethingElseIsStillAFailedCallWithItsKey(): void
    {
        $transport = new class () implements Transport {
            public function send(#[\SensitiveParameter] Request $request, float $timeout): Response
            {
                throw new \RuntimeException('connection reset by peer for "https://a.test/api/v2/line/create?iccid=8910300000005211234". Is the server down? Try later');
            }
        };
        $esimba = new Esimba(new Config('https://a.test/api/v2', 'k', 't', retries: 0), $transport);
        $key = Esimba::newIdempotencyKey();

        try {
            $esimba->orders()->create(LineOrder::forBundle(42, 1024), new RequestOptions(idempotencyKey: $key));
            self::fail('Expected a TransportException');
        } catch (TransportException $e) {
            // The order may have reached the server: unknown, and the key is there to look it up by.
            self::assertFalse($e->certainlyNotPerformed());
            self::assertFalse($e->isRetryable());
            self::assertSame($key, $e->idempotencyKey());
            self::assertStringContainsString('connection reset by peer', $e->getMessage());
            // What the transport quoted of the query stays out of the message, and out of the cause.
            self::assertStringNotContainsString('8910300000005211234', $e->getMessage());
            // Only the query string of the address is cut: the words around it stay as they were.
            self::assertStringEndsWith('for "https://a.test/api/v2/line/create". Is the server down? Try later', $e->getMessage());
            $cause = $e->getPrevious();
            self::assertInstanceOf(TransportCause::class, $cause);
            self::assertSame('RuntimeException', $cause->thrownClass());
            self::assertStringNotContainsString('8910300000005211234', $cause->getMessage());
            self::assertStringEndsWith('for "https://a.test/api/v2/line/create". Is the server down? Try later', $cause->getMessage());
        }
    }

    public function testWhatATransportOfTheCallersOwnThrewIsKeptAsTextWithoutTheRequestItHeld(): void
    {
        // A transport built on an HTTP client lets the client's exception through, and that one
        // holds the request it failed on, with the keys in its headers.
        $transport = new class () implements Transport {
            public function send(#[\SensitiveParameter] Request $request, float $timeout): Response
            {
                $sent = (new Psr17Factory())->createRequest($request->method, $request->url);
                foreach ($request->headers as $name => $value) {
                    $sent = $sent->withHeader($name, $value);
                }

                throw new class ($sent) extends \RuntimeException {
                    public function __construct(public readonly RequestInterface $request)
                    {
                        parent::__construct('socket closed');
                    }
                };
            }
        };
        $esimba = new Esimba(new Config('https://a.test/api/v2', 'SECRET-API-KEY', 'SECRET-ACCESS-TOKEN', retries: 0), $transport);

        // Arguments kept in stack traces, as on a developer's machine: the setting that shows the most.
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        try {
            $esimba->account()->balance();
            self::fail('Expected a TransportException');
        } catch (TransportException $e) {
            foreach ([print_r($e, true), (string) $e] as $printed) {
                self::assertStringNotContainsString('SECRET-API-KEY', $printed);
                self::assertStringNotContainsString('SECRET-ACCESS-TOKEN', $printed);
            }
            $cause = $e->getPrevious();
            self::assertInstanceOf(TransportCause::class, $cause);
            self::assertSame('RuntimeException@anonymous', $cause->thrownClass());
            self::assertSame('RuntimeException@anonymous: socket closed', $cause->getMessage());
        } finally {
            if ($ignoreArgs !== false) {
                ini_set('zend.exception_ignore_args', $ignoreArgs);
            }
        }
    }

    public function testATransportExceptionMadeByATransportOfTheCallersOwnKeepsItsCauseAsTextToo(): void
    {
        // A transport that follows the contract makes the TransportException itself and hands it
        // what its HTTP client threw: that exception holds the request, with the keys in its headers.
        $sent = (new Psr17Factory())->createRequest('GET', 'https://a.test/api/v2/lines')
            ->withHeader('apiKey', 'SECRET-API-KEY')
            ->withHeader('accessToken', 'SECRET-ACCESS-TOKEN');
        $thrownByTheClient = new class ($sent) extends \RuntimeException {
            public function __construct(public readonly RequestInterface $request)
            {
                parent::__construct('socket closed');
            }
        };

        // Arguments kept in stack traces, as on a developer's machine: the setting that shows the most.
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        try {
            $made = [
                TransportException::noAnswer('GET lines failed', false, $thrownByTheClient),
                TransportException::neverSent('GET lines failed', true, $thrownByTheClient),
            ];
        } finally {
            if ($ignoreArgs !== false) {
                ini_set('zend.exception_ignore_args', $ignoreArgs);
            }
        }

        foreach ($made as $e) {
            foreach ([print_r($e, true), (string) $e] as $printed) {
                self::assertStringNotContainsString('SECRET-API-KEY', $printed);
                self::assertStringNotContainsString('SECRET-ACCESS-TOKEN', $printed);
            }
            $cause = $e->getPrevious();
            self::assertInstanceOf(TransportCause::class, $cause);
            self::assertSame('RuntimeException@anonymous: socket closed', $cause->getMessage());
        }

        // Another TransportException, whose own cause is text already, and a cause that is text stay what they are.
        $own = TransportException::noAnswer('the first try');
        self::assertSame($own, TransportException::noAnswer('the second try', false, $own)->getPrevious());
        $text = TransportCause::of(new \RuntimeException('socket closed'));
        self::assertSame($text, TransportException::neverSent('not sent', true, $text)->getPrevious());
        self::assertNull(TransportException::noAnswer('no cause')->getPrevious());
    }

    public function testAnExceptionOfTheSdksOwnClassThatHidesWhatTheClientThrewIsKeptAsTextAsWell(): void
    {
        // An exception of one of the SDK's classes says nothing about its cause: a transport of the
        // caller's own may wrap what its HTTP client threw into an EsimbaException and throw that.
        $transport = new class () implements Transport {
            public function send(#[\SensitiveParameter] Request $request, float $timeout): Response
            {
                $sent = (new Psr17Factory())->createRequest($request->method, $request->url);
                foreach ($request->headers as $name => $value) {
                    $sent = $sent->withHeader($name, $value);
                }
                $thrownByTheClient = new class ($sent) extends \RuntimeException {
                    public function __construct(public readonly RequestInterface $request)
                    {
                        parent::__construct('socket closed');
                    }
                };

                throw new EsimbaException('my transport failed', 0, $thrownByTheClient);
            }
        };
        $esimba = new Esimba(new Config('https://a.test/api/v2', 'SECRET-API-KEY', 'SECRET-ACCESS-TOKEN', retries: 0), $transport);

        // Arguments kept in stack traces, as on a developer's machine: the setting that shows the most.
        $ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        try {
            $esimba->account()->balance();
            self::fail('Expected a TransportException');
        } catch (TransportException $e) {
            foreach ([print_r($e, true), (string) $e] as $printed) {
                self::assertStringNotContainsString('SECRET-API-KEY', $printed);
                self::assertStringNotContainsString('SECRET-ACCESS-TOKEN', $printed);
            }
            $cause = $e->getPrevious();
            self::assertInstanceOf(TransportCause::class, $cause);
            self::assertSame(EsimbaException::class, $cause->thrownClass());
            self::assertSame(EsimbaException::class . ': my transport failed', $cause->getMessage());
            // What it hid is text as well.
            self::assertInstanceOf(TransportCause::class, $cause->getPrevious());
            self::assertSame('RuntimeException@anonymous: socket closed', $cause->getPrevious()->getMessage());
        } finally {
            if ($ignoreArgs !== false) {
                ini_set('zend.exception_ignore_args', $ignoreArgs);
            }
        }
    }

    public function testAMistakeInsideATransportOfTheCallersOwnDoesNotLoseTheKeyEither(): void
    {
        foreach ([new \DomainException('stream already closed'), new \TypeError('wrong type')] as $thrown) {
            $transport = new class ($thrown) implements Transport {
                public function __construct(private readonly \Throwable $thrown)
                {
                }

                public function send(#[\SensitiveParameter] Request $request, float $timeout): Response
                {
                    throw $this->thrown;
                }
            };
            $esimba = new Esimba(new Config('https://a.test/api/v2', 'k', 't'), $transport);

            try {
                $esimba->lines()->refill('8910300000005211234', amountMb: 1024);
                self::fail('Expected a TransportException');
            } catch (TransportException $e) {
                // It may have been thrown after the request left: unknown, not repeated, the key kept.
                self::assertFalse($e->certainlyNotPerformed());
                self::assertNotNull($e->idempotencyKey());
                $cause = $e->getPrevious();
                self::assertInstanceOf(TransportCause::class, $cause);
                self::assertSame($thrown::class, $cause->thrownClass());
                self::assertSame($thrown::class . ': ' . $thrown->getMessage(), $cause->getMessage());
            }
        }
    }

    public function testARefusalFromATransportThatGivesHeadersAsListsIsStillARefusal(): void
    {
        // PSR-7 gives every header as a list of values; a transport of the caller's own may pass them on so.
        $transport = new class () implements Transport {
            public function send(#[\SensitiveParameter] Request $request, float $timeout): Response
            {
                $headers = ['X-Request-Id' => ['req-7'], 'Content-Type' => ['application/json']];

                return new Response(400, $headers, '{"ack":"fail","reason":"No","code":"payment_failed"}');
            }
        };
        $logger = new class () extends \Psr\Log\AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            /**
             * @param mixed[] $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = (string) $message;
            }
        };

        foreach ([null, $logger] as $withLogger) {
            $esimba = new Esimba(new Config('https://a.test/api/v2', 'k', 't', retries: 0), $transport, $withLogger);

            try {
                $answer = $esimba->orders()->create(LineOrder::forBundle(42, 1024));
                self::fail('A refused order came back as an answer: ' . json_encode($answer->toArray()));
            } catch (\Esimba\Sdk\Exception\PaymentException $e) {
                self::assertSame(ErrorCode::PAYMENT_FAILED, $e->errorCode());
                self::assertSame('req-7', $e->requestId());
                self::assertFalse($e->certainlyNotPerformed());
                self::assertNotNull($e->idempotencyKey());
            }
        }
        self::assertCount(1, $logger->lines);
        self::assertStringContainsString('refused', $logger->lines[0]);
    }

    public function testHeadersOfAnyShapeAreReadAsStrings(): void
    {
        /** @var array<string, mixed> $headers */
        $headers = [
            'Retry-After' => ['3'], 'X-Many' => ['a', 'b'], 'X-Number' => 7, 'X-Nothing' => null, 'X-Object' => new \stdClass(),
            'X-Request-Id' => new class () implements \Stringable {
                public function __toString(): string
                {
                    return 'req-7';
                }
            },
            'X-Mixed' => ['a', ['nested'], null, 1.5],
        ];
        // Made around the documented type on purpose: a transport that does not keep to it is the point.
        $response = (new \ReflectionClass(Response::class))->newInstance(429, $headers);

        self::assertSame('req-7', $response->header('X-Request-Id'));
        self::assertSame('a, 1.5', $response->header('X-Mixed'));
        self::assertSame('3', $response->header('retry-after'));
        self::assertSame('a, b', $response->header('X-Many'));
        self::assertSame('7', $response->header('X-Number'));
        self::assertSame('', $response->header('X-Nothing'));
        self::assertSame('', $response->header('X-Object'));
    }

    private static function refusal(string $code, int $status): Response
    {
        return FakeTransport::json(['ack' => 'fail', 'reason' => 'No', 'code' => $code], $status);
    }
}
