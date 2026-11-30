<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Config;
use Esimba\Sdk\ErrorCode;
use Esimba\Sdk\Exception\ApiException;
use Esimba\Sdk\Exception\IdempotencyException;
use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\RateLimitException;
use Esimba\Sdk\Exception\ServerException;
use Esimba\Sdk\Exception\TransportException;
use Esimba\Sdk\Exception\UnexpectedResponseException;
use Esimba\Sdk\Http\ErrorParser;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\Http\RequestSender;
use Esimba\Sdk\Http\Response;
use Esimba\Sdk\Http\RetryPolicy;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\Testing\FakeTransport;
use Esimba\Sdk\Tests\Unit\Support\RecordingSleeper;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class RequestSenderTest extends TestCase
{
    private FakeTransport $transport;

    private RecordingSleeper $sleeper;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->sleeper = new RecordingSleeper();
    }

    private function sender(int $retries = 3, bool $autoIdempotency = true, ?string $userAgent = null, ?AbstractLogger $logger = null): RequestSender
    {
        return new RequestSender(
            new Config('https://api.test/api/v2/', 'key-1', 'token-1', 30.0, $retries, $userAgent, $autoIdempotency),
            $this->transport,
            new RetryPolicy($retries, 1.0, 15.0, static fn (): float => 0.0),
            $this->sleeper,
            new ErrorParser(),
            $logger,
        );
    }

    public function testEveryRequestCarriesTheKeysAndAsksForJson(): void
    {
        $this->transport->push(FakeTransport::json(['ack' => 'success']));

        $this->sender(userAgent: 'my-shop/2.1')->get('/account_balance');

        $request = $this->transport->requests()[0];
        self::assertSame('GET', $request->method);
        self::assertSame('https://api.test/api/v2/account_balance', $request->url);
        self::assertSame('application/json', $request->header('Accept'));
        self::assertSame('key-1', $request->header('apiKey'));
        self::assertSame('token-1', $request->header('accessToken'));
        self::assertSame('my-shop/2.1 esimba-php-sdk/' . Esimba::VERSION . ' php/' . PHP_VERSION, $request->header('User-Agent'));
        self::assertNull($request->body);
        self::assertNull($request->header('Content-Type'));
        self::assertNull($request->header('Idempotency-Key'));
        self::assertNull($request->header('X-Request-Id'));
    }

    public function testQueryIsEncodedAndBodyIsJson(): void
    {
        $this->transport->push(FakeTransport::json([]), FakeTransport::json([]), FakeTransport::json([]));
        $sender = $this->sender();

        $sender->get('lines', ['page' => 2, 'q' => 'a b&c']);
        $sender->post('line/123/block', ['reason' => 'Απώλεια/κλοπή']);
        $sender->put('line/123/update_notes');

        [$get, $post, $put] = $this->transport->requests();
        self::assertSame('https://api.test/api/v2/lines?page=2&q=a%20b%26c', $get->url);
        self::assertSame('{"reason":"Απώλεια/κλοπή"}', $post->body);
        self::assertSame('application/json', $post->header('Content-Type'));
        self::assertSame('PUT', $put->method);
        self::assertSame('{}', $put->body);
    }

    public function testSuccessKeepsTheBodyAsSentAndExposesTheRequestId(): void
    {
        $this->transport->push(FakeTransport::json(['ack' => 'success', 'data' => ['balance' => 12.5]], 200, ['X-Request-Id' => 'req-1']));

        $response = $this->sender()->get('account_balance');

        self::assertSame(['ack' => 'success', 'data' => ['balance' => 12.5]], $response->toArray());
        self::assertSame('req-1', $response->requestId());
        self::assertSame(200, $response->httpStatus());
    }

    public function testEmptyBodyIsAnEmptyResponse(): void
    {
        $this->transport->push(new Response(204));

        self::assertSame([], $this->sender()->put('line/1/update_notes', ['notes' => 'x'])->toArray());
    }

    public function testSuccessThatIsAJsonScalarIsAnError(): void
    {
        $this->transport->push(new Response(200, [], '"ok"'));

        $this->expectException(UnexpectedResponseException::class);
        $this->expectExceptionMessage('not a JSON object or list');

        $this->sender()->get('bundles');
    }

    public function testSuccessThatIsNotJsonIsAnError(): void
    {
        $this->transport->push(new Response(200, ['X-Request-Id' => 'req-9'], '<html>ok</html>'));

        try {
            $this->sender()->get('bundles');
            self::fail('Expected an UnexpectedResponseException');
        } catch (UnexpectedResponseException $e) {
            // Not a refusal: a catch written for an ApiException must not take it for one.
            self::assertNotContains(ApiException::class, class_parents($e));
            self::assertSame(200, $e->httpStatus());
            self::assertSame('req-9', $e->requestId());
            self::assertSame('<html>ok</html>', $e->rawBody());
        }
    }

    public function testGetIsRepeatedOnServerErrorsWithGrowingPauses(): void
    {
        $this->transport->push(new Response(502, [], '<html>Bad gateway</html>'), FakeTransport::json(['error_info' => ['code' => 'temporarily_unavailable']], 503), new Response(500), FakeTransport::json(['ok' => true]));

        $response = $this->sender()->get('bundles');

        self::assertSame(['ok' => true], $response->toArray());
        self::assertCount(4, $this->transport->requests());
        self::assertSame([1.0, 2.0, 4.0], $this->sleeper->slept);
    }

    public function testRepeatsStopAfterTheConfiguredNumber(): void
    {
        $this->transport->push(new Response(500), new Response(500), new Response(500));

        try {
            $this->sender(retries: 2)->get('bundles');
            self::fail('Expected a ServerException');
        } catch (ServerException $e) {
            self::assertSame(500, $e->httpStatus());
        }
        self::assertCount(3, $this->transport->requests());
    }

    public function testRateLimitWaitsAsLongAsTheServerAsked(): void
    {
        $limited = FakeTransport::json(['message' => 'Too Many Attempts.', 'code' => 'rate_limited'], 429, ['Retry-After' => '7']);
        $this->transport->push($limited, FakeTransport::json(['ok' => true]));

        $this->sender()->get('lines');

        self::assertSame([7.0], $this->sleeper->slept);
    }

    public function testRateLimitThatAsksForALongWaitIsNotWaitedOut(): void
    {
        $this->transport->push(FakeTransport::json(['message' => 'Too Many Attempts.', 'code' => 'rate_limited'], 429, ['Retry-After' => '60']));

        try {
            $this->sender()->get('lines');
            self::fail('Expected a RateLimitException');
        } catch (RateLimitException $e) {
            self::assertSame(60.0, $e->retryAfter());
            self::assertSame([], $this->sleeper->slept);
            self::assertCount(1, $this->transport->requests());
        }
    }

    public function testCatalogueBeingBuiltIsWaitedOut(): void
    {
        $building = FakeTransport::json(['message' => 'The bundle list is being prepared', 'code' => 'temporarily_unavailable'], 503, ['Retry-After' => '10']);
        $this->transport->push($building, FakeTransport::json(['ok' => true]));

        self::assertSame(['ok' => true], $this->sender()->get('bundles')->toArray());
        self::assertSame([10.0], $this->sleeper->slept);
    }

    public function testRateLimitWithoutRetriesLeftSaysHowLongToWait(): void
    {
        $this->transport->push(FakeTransport::json(['message' => 'Too Many Attempts.', 'code' => 'rate_limited'], 429, ['Retry-After' => '7']));

        try {
            $this->sender(retries: 0)->get('lines');
            self::fail('Expected a RateLimitException');
        } catch (RateLimitException $e) {
            self::assertSame(7.0, $e->retryAfter());
            self::assertSame([], $this->sleeper->slept);
        }
    }

    public function testNetworkFailureOfAReadIsRepeated(): void
    {
        $this->transport->push(TransportException::noAnswer('timeout', true), FakeTransport::json(['ok' => true]));

        self::assertSame(['ok' => true], $this->sender()->get('lines')->toArray());
    }

    public function testNetworkFailureThatCannotPassIsNotRepeated(): void
    {
        $this->transport->push(TransportException::noAnswer('bad certificate'));

        $this->expectException(TransportException::class);
        try {
            $this->sender()->get('lines');
        } finally {
            self::assertCount(1, $this->transport->requests());
        }
    }

    public function testAWriteWithoutAKeyThatMayHaveRunIsNotSentAgain(): void
    {
        $this->transport->push(TransportException::noAnswer('timeout', true));
        try {
            $this->sender()->post('line/1/block', ['reason' => 'lost']);
            self::fail('Expected a TransportException');
        } catch (TransportException) {
            self::assertCount(1, $this->transport->requests());
        }

        $this->transport->push(new Response(503));
        try {
            $this->sender()->put('line/1/update_notes', ['notes' => 'x']);
            self::fail('Expected a ServerException');
        } catch (ServerException) {
            self::assertCount(2, $this->transport->requests());
        }
    }

    public function testAWriteWithoutAKeyThatDidNotStartIsSentAgain(): void
    {
        $this->transport->push(
            TransportException::neverSent('no connection'),
            new Response(429, ['Retry-After' => '2']),
            FakeTransport::json(['ack' => 'success']),
        );

        $this->sender()->post('line/1/block', ['reason' => 'lost']);

        $requests = $this->transport->requests();
        self::assertCount(3, $requests);
        self::assertSame([1.0, 2.0], $this->sleeper->slept);
        foreach ($requests as $request) {
            self::assertNull($request->header('Idempotency-Key'));
            self::assertSame('{"reason":"lost"}', $request->body);
        }
    }

    public function testOrderGetsAnIdempotencyKeyAndRepeatsWithTheSameKeyAndBody(): void
    {
        $this->transport->push(
            TransportException::neverSent('no connection'),
            new Response(429, ['Retry-After' => '2']),
            FakeTransport::json(['ack' => 'success']),
        );

        $this->sender()->post('line/create', ['bundle_id' => 5, 'refill_mb' => 1024], null, true);

        $requests = $this->transport->requests();
        self::assertCount(3, $requests);
        $key = $requests[0]->header('Idempotency-Key');
        self::assertNotNull($key);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $key);
        foreach ($requests as $request) {
            self::assertSame($key, $request->header('Idempotency-Key'));
            self::assertSame($requests[0]->body, $request->body);
        }
    }

    /**
     * @return iterable<string, array{Response|TransportException}>
     */
    public static function failuresAfterWhichAnOrderMayHaveRun(): iterable
    {
        yield 'timeout' => [TransportException::noAnswer('timeout', true)];
        yield 'broken transfer' => [TransportException::noAnswer('recv failure', true)];
        yield '500' => [new Response(500)];
        yield '502' => [new Response(502)];
        yield '503' => [new Response(503)];
        yield '504' => [new Response(504)];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('failuresAfterWhichAnOrderMayHaveRun')]
    public function testAnOrderThatMayHaveRunIsNotSentAgain(Response|TransportException $failure): void
    {
        $this->transport->push($failure, FakeTransport::json(['ack' => 'success']));

        try {
            $this->sender()->post('line/create', ['bundle_id' => 5], null, true);
            self::fail('Expected the failure to reach the caller');
        } catch (TransportException|ServerException) {
            self::assertCount(1, $this->transport->requests());
            self::assertSame([], $this->sleeper->slept);
        }
    }

    public function testTheSameFailuresOfAReadAreRepeated(): void
    {
        $this->transport->push(TransportException::noAnswer('timeout', true), new Response(500), new Response(502), FakeTransport::json(['ack' => 'success']));

        $this->sender()->get('lines');

        self::assertCount(4, $this->transport->requests());
    }

    public function testCallsThatChargeGetALongerTimeout(): void
    {
        $this->transport->push(FakeTransport::json([]), FakeTransport::json([]), FakeTransport::json([]), FakeTransport::json([]), FakeTransport::json([]));
        $sender = $this->sender();

        $sender->post('line/create', ['bundle_id' => 5], null, true);
        $sender->post('line/create', ['bundle_id' => 5], new RequestOptions(timeout: 300.0), true);
        $sender->post('line/create', ['bundle_id' => 5], new RequestOptions(timeout: 90.0), true);
        $sender->post('line/1/block', ['reason' => 'lost'], new RequestOptions(timeout: 20.0));
        $sender->get('lines');

        self::assertSame([90.0, 300.0, 90.0, 20.0, 30.0], $this->transport->timeouts());
    }

    public function testACallThatChargesCannotBeGivenUpEarly(): void
    {
        try {
            $this->sender()->post('line/create', ['bundle_id' => 5], new RequestOptions(timeout: 89.9), true);
            self::fail('Expected an InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('90 seconds or more', $e->getMessage());
            // Refused before anything was sent, not quietly raised.
            self::assertSame([], $this->transport->requests());
        }
    }

    public function testAConfiguredTimeoutLongerThanTheChargingOneIsKept(): void
    {
        $this->transport->push(FakeTransport::json([]));
        $sender = new RequestSender(
            new Config('https://api.test/api/v2', 'key-1', 'token-1', 120.0),
            $this->transport,
            new RetryPolicy(0),
            $this->sleeper,
        );

        $sender->post('line/create', ['bundle_id' => 5], null, true);

        self::assertSame([120.0], $this->transport->timeouts());
    }

    public function testEveryOrderGetsItsOwnKey(): void
    {
        $this->transport->push(FakeTransport::json([]), FakeTransport::json([]));
        $sender = $this->sender();

        $sender->post('line/create', ['bundle_id' => 5], null, true);
        $sender->post('line/create', ['bundle_id' => 5], null, true);

        [$first, $second] = $this->transport->requests();
        self::assertNotSame($first->header('Idempotency-Key'), $second->header('Idempotency-Key'));
    }

    public function testCallersOwnIdempotencyKeyIsUsed(): void
    {
        $this->transport->push(FakeTransport::json([]));

        $this->sender()->post('line/create', ['bundle_id' => 5], new RequestOptions(idempotencyKey: '0b0e7a52-7d0c-4f5e-9d53-3a0d7f0d2a11'), true);

        self::assertSame('0b0e7a52-7d0c-4f5e-9d53-3a0d7f0d2a11', $this->transport->requests()[0]->header('Idempotency-Key'));
    }

    public function testIdempotencyKeyForACallThatIgnoresItIsRefusedBeforeSending(): void
    {
        $options = new RequestOptions(idempotencyKey: '0b0e7a52-7d0c-4f5e-9d53-3a0d7f0d2a11');

        foreach (['post', 'put', 'get'] as $method) {
            try {
                match ($method) {
                    'post' => $this->sender()->post('line/1/block', ['reason' => 'lost'], $options),
                    'put'  => $this->sender()->put('line/1/update_notes', ['notes' => 'x'], $options),
                    'get'  => $this->sender()->get('lines', [], $options),
                };
                self::fail('Expected an InvalidArgumentException for ' . $method);
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('idempotencyKey', $e->getMessage());
            }
        }
        self::assertSame([], $this->transport->requests());
    }

    public function testIdempotencyKeyMustBeAUuid(): void
    {
        $this->expectException(InvalidArgumentException::class);
        try {
            $this->sender()->post('line/create', ['bundle_id' => 5], new RequestOptions(idempotencyKey: 'order-42'), true);
        } finally {
            self::assertSame([], $this->transport->requests());
        }
    }

    public function testIdempotencyKeyWithATrailingLineBreakIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RequestOptions(idempotencyKey: "0b0e7a52-7d0c-4f5e-9d53-3a0d7f0d2a11\n");
    }

    public function testClientRequestIdIsLimitedToWhatTheServerKeeps(): void
    {
        self::assertSame(str_repeat('a', 128), (new RequestOptions(clientRequestId: str_repeat('a', 128)))->clientRequestId);

        foreach (['', str_repeat('a', 129), "job-42\n", 'παραγγελία'] as $wrong) {
            try {
                new RequestOptions(clientRequestId: $wrong);
                self::fail('Expected an InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('clientRequestId', $e->getMessage());
            }
        }
    }

    public function testTimeoutOfACallMustBeAPositiveFiniteNumber(): void
    {
        foreach ([0.0, -1.0, NAN, INF] as $wrong) {
            try {
                new RequestOptions(timeout: $wrong);
                self::fail('Expected an InvalidArgumentException');
            } catch (InvalidArgumentException $e) {
                self::assertStringContainsString('timeout', $e->getMessage());
            }
        }
    }

    public function testTimeoutOfACallReplacesTheConfiguredOne(): void
    {
        $this->transport->push(FakeTransport::json([]), FakeTransport::json([]));
        $sender = $this->sender();

        $sender->get('lines');
        $sender->get('lines', [], new RequestOptions(timeout: 2.5));

        self::assertSame([30.0, 2.5], $this->transport->timeouts());
    }

    public function testRetryAfterZeroStillWaitsBeforeRepeating(): void
    {
        $this->transport->push(new Response(503, ['Retry-After' => '0']), FakeTransport::json(['ok' => true]));

        $this->sender()->get('bundles');

        self::assertSame([1.0], $this->sleeper->slept);
    }

    public function testRedirectIsAnErrorAndIsNotRepeated(): void
    {
        $this->transport->push(new Response(302, ['Location' => 'https://www.api.test/api/v2/lines?common_filter=8910300000005211234']));

        try {
            $this->sender()->get('lines');
            self::fail('Expected an ApiException');
        } catch (ApiException $e) {
            self::assertSame(302, $e->httpStatus());
            self::assertCount(1, $this->transport->requests());
            self::assertStringContainsString('to "https://www.api.test/api/v2/lines"', $e->getMessage());
        }
    }

    public function testAConflictOverTheKeyGoesToTheCallerAtOnce(): void
    {
        $conflict = FakeTransport::json(['message' => 'in progress', 'error_info' => ['code' => ErrorCode::IDEMPOTENCY_CONFLICT]], 409);
        $this->transport->push($conflict, FakeTransport::json(['ack' => 'success']));

        try {
            $this->sender()->post('line/create', ['bundle_id' => 5], null, true);
            self::fail('Expected an IdempotencyException');
        } catch (IdempotencyException $e) {
            self::assertSame(ErrorCode::IDEMPOTENCY_CONFLICT, $e->errorCode());
            // Not asked again: a chain of repeats could outlast the server's guard of the first request.
            self::assertCount(1, $this->transport->requests());
            self::assertSame([], $this->sleeper->slept);
        }
    }

    public function testNumbersTooBigForAnIntegerStayExact(): void
    {
        $this->transport->push(new Response(200, [], '{"iccid":89852000000000000001,"count":3}'));

        self::assertSame(['iccid' => '89852000000000000001', 'count' => 3], $this->sender()->get('line/1/get_details')->toArray());
    }

    public function testWithAutoIdempotencyOffAnOrderHasNoKeyAndIsNotRepeated(): void
    {
        $this->transport->push(new Response(500));

        try {
            $this->sender(autoIdempotency: false)->post('line/create', ['bundle_id' => 5], null, true);
            self::fail('Expected a ServerException');
        } catch (ServerException) {
            self::assertCount(1, $this->transport->requests());
            self::assertNull($this->transport->requests()[0]->header('Idempotency-Key'));
        }
    }

    public function testAKeyUsedWithAnotherBodyIsNotRepeated(): void
    {
        $this->transport->push(FakeTransport::json(['message' => 'other body', 'error_info' => ['code' => ErrorCode::IDEMPOTENCY_KEY_MISMATCH]], 422));

        try {
            $this->sender()->post('line/create', ['bundle_id' => 6], null, true);
            self::fail('Expected an IdempotencyException');
        } catch (IdempotencyException $e) {
            self::assertSame(ErrorCode::IDEMPOTENCY_KEY_MISMATCH, $e->errorCode());
            self::assertCount(1, $this->transport->requests());
        }
    }

    public function testWithoutAKeyAnOrderStillGetsTheLongerTimeoutAndTheSameCarefulRepeat(): void
    {
        $this->transport->push(TransportException::neverSent('no connection'), FakeTransport::json(['ack' => 'success']));

        $this->sender(autoIdempotency: false)->post('line/create', ['bundle_id' => 5], null, true);

        self::assertCount(2, $this->transport->requests());
        self::assertNull($this->transport->requests()[0]->header('Idempotency-Key'));
        self::assertSame([90.0, 90.0], $this->transport->timeouts());
    }

    public function testAFailedCallSaysWhichKeyItWentWith(): void
    {
        $this->transport->push(TransportException::noAnswer('timeout', true), new Response(500), FakeTransport::json(['ack' => 'fail', 'code' => 'payment_failed'], 400), new Response(500));
        $sender = $this->sender();

        // The key the SDK made itself: the only way for the caller to learn it.
        try {
            $sender->post('line/create', ['bundle_id' => 5], null, true);
            self::fail('Expected a TransportException');
        } catch (TransportException $e) {
            self::assertNotNull($e->idempotencyKey());
            self::assertSame($this->transport->requests()[0]->header('Idempotency-Key'), $e->idempotencyKey());
        }

        // The caller's own key, on a server failure and on a refusal alike.
        $own = '5f0c2b0e-1d1c-4f6e-9a57-0d2f5a3f8b11';
        foreach ([ServerException::class, ApiException::class] as $expected) {
            try {
                $sender->post('line/create', ['bundle_id' => 5], new RequestOptions(idempotencyKey: $own), true);
                self::fail('Expected ' . $expected);
            } catch (ApiException $e) {
                self::assertInstanceOf($expected, $e);
                self::assertSame($own, $e->idempotencyKey());
            }
        }

        // A call that carries no key has none to report.
        try {
            $sender->post('line/1/block', ['reason' => 'lost']);
            self::fail('Expected a ServerException');
        } catch (ServerException $e) {
            self::assertNull($e->idempotencyKey());
        }
    }

    public function testACallGivenATimeLimitCutsItsTriesToFit(): void
    {
        $this->transport->push(FakeTransport::json(['ok' => true]), FakeTransport::json(['ok' => true]));
        $sender = $this->sender();

        $sender->get('request/1', [], null, 5.0);
        $sender->get('request/1', [], null, 0.0);

        [$cut, $shortest] = $this->transport->timeouts();
        self::assertGreaterThan(4.0, $cut);
        self::assertLessThanOrEqual(5.0, $cut);
        // Even with no time left a try gets a second: a timeout of zero would mean "no timeout".
        self::assertSame(1.0, $shortest);
    }

    public function testACallGivenATimeLimitDoesNotRetryPastIt(): void
    {
        $this->transport->push(new Response(500, ['X-Request-Id' => 'req-1']), FakeTransport::json(['ok' => true]));

        try {
            // The pause before a second try is a second: more than is left.
            $this->sender()->get('request/1', [], null, 0.5);
            self::fail('Expected a ServerException');
        } catch (ServerException $e) {
            self::assertSame('req-1', $e->requestId());
            self::assertCount(1, $this->transport->requests());
            self::assertSame([], $this->sleeper->slept);
        }
    }

    public function testClientRequestIdGoesToTheRequestIdHeader(): void
    {
        $this->transport->push(FakeTransport::json([]));

        $this->sender()->get('lines', [], new RequestOptions(clientRequestId: 'job-42'));

        self::assertSame('job-42', $this->transport->requests()[0]->header('X-Request-Id'));
    }

    public function testHeaderValuesWithLineBreaksAreRefusedBeforeSending(): void
    {
        $this->expectException(InvalidArgumentException::class);
        try {
            $this->sender()->get('lines', [], new RequestOptions(clientRequestId: "a\r\nX-Evil: 1"));
        } finally {
            self::assertSame([], $this->transport->requests());
        }
    }

    public function testKeysAreMaskedWhenARequestIsDumped(): void
    {
        $this->transport->push(FakeTransport::json([]));
        $this->sender()->get('lines');

        $request = $this->transport->requests()[0];
        $dump = print_r($request, true);

        self::assertStringNotContainsString('key-1', $dump);
        self::assertStringNotContainsString('token-1', $dump);
        self::assertStringContainsString('https://api.test/api/v2/lines', $dump);
        self::assertSame('key-1', $request->header('apiKey'));
    }

    public function testKeysStayOutOfTheStackTraceOfAFailure(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        try {
            // Nothing is queued: FakeTransport throws from inside send(), with the request among the arguments.
            $this->sender()->get('lines');
            self::fail('Expected a LogicException');
        } catch (\LogicException $e) {
            $arguments = [];
            foreach ($e->getTrace() as $frame) {
                foreach ($frame['args'] ?? [] as $argument) {
                    $arguments[] = $argument;
                }
            }

            self::assertNotSame([], $arguments);
            foreach ($arguments as $argument) {
                self::assertNotInstanceOf(\Esimba\Sdk\Http\Request::class, $argument);
            }
            $dump = var_export(array_map(static fn (mixed $a): mixed => is_object($a) ? $a::class : $a, $arguments), true);
            self::assertStringNotContainsString('key-1', $dump);
            self::assertStringNotContainsString('token-1', $dump);
        } finally {
            if ($previous !== false) {
                ini_set('zend.exception_ignore_args', $previous);
            }
        }
    }

    public function testErrorTextsAndLogLinesDoNotNameABrand(): void
    {
        try {
            new Config('not a url', 'k', 't');
            self::fail('Expected a ConfigException');
        } catch (\Esimba\Sdk\Exception\ConfigException $e) {
            self::assertStringNotContainsStringIgnoringCase('esimba', $e->getMessage());
        }

        foreach ([new Response(302, ['Location' => 'https://x.test/']), new Response(500), new Response(200, [], '<html>')] as $response) {
            $this->transport->push($response);
            try {
                $this->sender(retries: 0)->get('lines');
                self::fail('Expected an ApiException');
            } catch (ApiException|UnexpectedResponseException $e) {
                self::assertStringNotContainsStringIgnoringCase('esimba', $e->getMessage());
            }
        }
    }

    public function testALoggerThatFailsDoesNotBreakTheCall(): void
    {
        $logger = new class () extends AbstractLogger {
            /**
             * @param mixed[] $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                throw new \RuntimeException('the log disk is full');
            }
        };
        $this->transport->push(FakeTransport::json(['ok' => true]));

        self::assertSame(['ok' => true], $this->sender(logger: $logger)->get('lines')->toArray());
    }

    public function testLoggerGetsRouteStatusAndRequestIdButNeverTheKeys(): void
    {
        $logger = new class () extends AbstractLogger {
            /** @var list<string> */
            public array $lines = [];

            /**
             * @param mixed[] $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->lines[] = json_encode([$level, (string) $message, $context], JSON_THROW_ON_ERROR);
            }
        };
        $this->transport->push(new Response(500, ['X-Request-Id' => 'req-a']), FakeTransport::json(['ok' => true], 200, ['X-Request-Id' => 'req-b']));

        $this->sender(logger: $logger)->get('lines');

        // One record per try: a warning for the try that failed, a debug for the one that went through.
        self::assertCount(2, $logger->lines);
        self::assertStringStartsWith('["warning","API request refused: ', $logger->lines[0]);
        self::assertStringStartsWith('["debug","API request",', $logger->lines[1]);
        foreach ($logger->lines as $number => $line) {
            $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($record);
            $context = $record[2] ?? null;
            self::assertIsArray($context);
            self::assertSame(['method', 'path', 'attempt', 'duration_ms', 'status', 'request_id', 'error_code'], array_keys($context));
            self::assertSame(['GET', $number + 1], [$context['method'], $context['attempt']]);
        }
        $all = implode("\n", $logger->lines);
        self::assertStringContainsString('"request_id":"req-a"', $all);
        self::assertStringContainsString('"request_id":"req-b"', $all);
        self::assertStringContainsString('"path":"lines"', $all);
        self::assertStringNotContainsString('key-1', $all);
        self::assertStringNotContainsString('token-1', $all);

        $logger->lines = [];
        $this->transport->push(TransportException::noAnswer('timeout', true), new Response(200, [], '<html>ok</html>'));
        try {
            $this->sender(logger: $logger)->get('lines', ['secret' => 'q-1']);
            self::fail('Expected an ApiException');
        } catch (ApiException|UnexpectedResponseException) {
            $logged = implode("\n", $logger->lines);
            self::assertSame(1, substr_count($logged, '"warning","API request got no answer: timeout"'));
            // A success that cannot be read is not logged as a refusal: the order most likely went through.
            self::assertSame(1, substr_count($logged, '"warning","API answer could not be read'));
            self::assertSame(0, substr_count($logged, 'API request refused'));
            self::assertStringNotContainsString('"debug"', $logged);
            self::assertStringNotContainsString('q-1', $logged);
        }
    }

    public function testAnEmptyBodyWithStatus200IsNotAnAnswer(): void
    {
        $this->transport->push(new Response(200, ['X-Request-Id' => 'req-9']));

        try {
            $this->sender(retries: 0)->get('account_balance');
            self::fail('Expected an UnexpectedResponseException');
        } catch (UnexpectedResponseException $e) {
            self::assertSame(200, $e->httpStatus());
            self::assertSame('req-9', $e->requestId());
            self::assertFalse($e->certainlyNotPerformed());
        }
    }

    public function testPathValuesAreEncodedAsOneSegmentEach(): void
    {
        self::assertSame('line/8910300000005211234/get_details', RequestSender::path('line/%s/get_details', '8910300000005211234'));
        self::assertSame('bundles/42', RequestSender::path('bundles/%s', 42));
        self::assertSame('line/..%2F..%2Faccount_balance%3Fa%3D1%23x/refill', RequestSender::path('line/%s/refill', '../../account_balance?a=1#x'));
        self::assertSame('a/b%20c/d%25', RequestSender::path('a/%s/%s', 'b c', 'd%'));
    }
}
