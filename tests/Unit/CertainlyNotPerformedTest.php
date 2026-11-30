<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\ErrorCode;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Exception\OrderPendingException;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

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

    public function testAJobRunAgainWithItsSavedKeySendsTheSameKey(): void
    {
        $key = Esimba::newIdempotencyKey();
        self::assertMatchesRegularExpression('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $key);
        self::assertNotSame($key, Esimba::newIdempotencyKey());

        $transport = (new FakeTransport())->push(FakeTransport::json(['sim_card' => []]), FakeTransport::json(['sim_card' => []]), FakeTransport::json(['sim_card' => []]));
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
            // What the transport quoted of the query stays out of the message; the cause keeps it.
            self::assertStringNotContainsString('8910300000005211234', $e->getMessage());
            // Only the query string of the address is cut: the words around it stay as they were.
            self::assertStringEndsWith('for "https://a.test/api/v2/line/create". Is the server down? Try later', $e->getMessage());
            self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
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
                self::assertSame($thrown, $e->getPrevious());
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

    public function testAFakeWithNothingQueuedIsAMistakeInTheTestNotAFailedCall(): void
    {
        try {
            Esimba::fake(new FakeTransport())->orders()->create(LineOrder::forBundle(42, 1024));
            self::fail('Expected a NoAnswerQueuedException');
        } catch (\Esimba\Sdk\Testing\NoAnswerQueuedException $e) {
            // A catch written for what the SDK throws, of either kind, must not swallow it: the test
            // that forgot an answer would pass by the branch that handles a failed order.
            self::assertNotContains(EsimbaException::class, class_parents($e));
            self::assertNotContains(\Esimba\Sdk\Exception\EsimbaThrowable::class, class_implements($e));
        }
    }

    public function testTheTwoWaysATransportExceptionIsMade(): void
    {
        self::assertTrue(TransportException::neverSent('no route to host')->certainlyNotPerformed());
        self::assertTrue(TransportException::neverSent('no route to host')->isRetryable());
        self::assertFalse(TransportException::neverSent('a name that cannot be a host', false)->isRetryable());
        self::assertFalse(TransportException::noAnswer('timeout', true)->certainlyNotPerformed());
        self::assertTrue(TransportException::noAnswer('timeout', true)->isRetryable());
        self::assertFalse(TransportException::noAnswer('bad certificate')->isRetryable());
    }

    private static function refusal(string $code, int $status): Response
    {
        return FakeTransport::json(['ack' => 'fail', 'reason' => 'No', 'code' => $code], $status);
    }
}
