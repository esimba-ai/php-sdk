<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Config;
use Esimba\Sdk\ErrorCode;
use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\InvalidRequestException;
use Esimba\Sdk\Exception\NotFoundException;
use Esimba\Sdk\Exception\OrderFailedException;
use Esimba\Sdk\Exception\OrderPendingException;
use Esimba\Sdk\Exception\TransportException;
use Esimba\Sdk\Http\ErrorParser;
use Esimba\Sdk\Http\RequestSender;
use Esimba\Sdk\Http\Response;
use Esimba\Sdk\Http\RetryPolicy;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\LineOrder;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\Response\ApiResponse;
use Esimba\Sdk\Services\OrdersService;
use Esimba\Sdk\Testing\FakeTransport;
use Esimba\Sdk\Tests\Unit\Support\RecordingSleeper;
use Esimba\Sdk\Tests\Unit\Support\WarningsAsExceptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class OrdersServiceTest extends TestCase
{
    private const string REQUEST_ID = '0f6f3f0a-7b1c-4d7e-9a52-3c1d2e4f5a6b';

    private FakeTransport $transport;

    private RecordingSleeper $sleeper;

    private OrdersService $orders;

    private RequestSender $sender;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->sleeper = new RecordingSleeper();
        $this->sender = $sender = new RequestSender(
            new Config('https://api.test/api/v2', 'key-1', 'token-1', retries: 2),
            $this->transport,
            new RetryPolicy(2, 1.0, 15.0, static fn (): float => 0.0),
            $this->sleeper,
            new ErrorParser(),
        );
        $this->orders = new OrdersService($sender, $this->sleeper);
    }

    private static function state(string $status): Response
    {
        return FakeTransport::json([
            'ack'        => 'success',
            'request_id' => self::REQUEST_ID,
            'status'     => $status,
            'result'     => $status === 'completed' ? ['type' => 'esim_create', 'sim_cards' => [['iccid' => '8910300000005211234', 'lpa_code' => 'LPA:1$a$b']]] : null,
        ]);
    }

    /**
     * @return array<array-key, mixed>
     */
    private function sentBody(int $index = 0): array
    {
        $decoded = json_decode((string) $this->transport->requests()[$index]->body, true);
        self::assertIsArray($decoded);

        return $decoded;
    }

    public function testCreateSendsTheOrderWithAKey(): void
    {
        $this->transport->push(FakeTransport::json(['ack' => 'success', 'sim_card' => ['iccid' => '8910300000005211234', 'lpa_code' => 'LPA:1$a$b']]));

        $response = $this->orders->create(LineOrder::forBundle(42, 1024));

        $request = $this->transport->requests()[0];
        self::assertSame('POST', $request->method);
        self::assertSame('https://api.test/api/v2/line/create', $request->url);
        self::assertSame(['bundle_id' => 42, 'count' => 1, 'refill_mb' => 1024], $this->sentBody());
        self::assertNotNull($request->header('Idempotency-Key'));
        self::assertIsArray($response['sim_card']);
        self::assertSame('8910300000005211234', $response['sim_card']['iccid']);
    }

    public function testCreateAsyncSendsTheOrderWithAKeyToItsOwnRoute(): void
    {
        $this->transport->push(FakeTransport::json(['ack' => 'success', 'request_id' => self::REQUEST_ID]));
        $key = '5f0c2b0e-1d1c-4f6e-9a57-0d2f5a3f8b11';

        $response = $this->orders->createAsync(LineOrder::forBundle(7), new RequestOptions(idempotencyKey: $key));

        $request = $this->transport->requests()[0];
        self::assertSame('https://api.test/api/v2/line/create_async', $request->url);
        self::assertSame($key, $request->header('Idempotency-Key'));
        self::assertSame(self::REQUEST_ID, $response['request_id']);
    }

    public function testAnOrderIsNotSentAgainAfterATimeout(): void
    {
        $this->transport->push(TransportException::noAnswer('timeout', true), FakeTransport::json(['ack' => 'success']));

        try {
            $this->orders->create(LineOrder::forBundle(42, 1024));
            self::fail('Expected a TransportException');
        } catch (TransportException $e) {
            self::assertFalse($e->certainlyNotPerformed());
            self::assertCount(1, $this->transport->requests());
            // What the caller needs to repeat this very order later.
            self::assertSame($this->transport->requests()[0]->header('Idempotency-Key'), $e->idempotencyKey());
        }
    }

    public function testARefusalOfAnOrderKeepsItsCode(): void
    {
        $this->transport->push(FakeTransport::json(['ack' => 'fail', 'reason' => 'Use /line/create_async', 'code' => ErrorCode::ASYNC_ORDER_REQUIRED], 400));

        try {
            $this->orders->create(LineOrder::forBundle(42, 1024));
            self::fail('Expected an InvalidRequestException');
        } catch (InvalidRequestException $e) {
            // The bundle is on sale: it is the other call that orders it.
            self::assertSame(ErrorCode::ASYNC_ORDER_REQUIRED, $e->errorCode());
        }
    }

    public function testAJobThatGoesFromCreateToCreateAsyncMayBeRunAgainWithItsKey(): void
    {
        $order = LineOrder::forBundle(42, 1024);
        $options = new RequestOptions(idempotencyKey: '5f0c2b0e-1d1c-4f6e-9a57-0d2f5a3f8b11');
        $sentToTheOtherCall = FakeTransport::json(['ack' => 'fail', 'reason' => 'Use /line/create_async', 'code' => ErrorCode::ASYNC_ORDER_REQUIRED], 400);
        $placed = FakeTransport::json(['ack' => 'success', 'request_id' => self::REQUEST_ID]);
        $this->transport->push($sentToTheOtherCall, $placed, $sentToTheOtherCall, $placed);

        // The same job twice through one object, as a queue worker that stays up runs it. The server
        // answers the second run as it did the first, so the key must pass both calls again.
        foreach ([1, 2] as $run) {
            try {
                $this->orders->create($order, $options);
                self::fail('Expected an InvalidRequestException in run ' . $run);
            } catch (InvalidRequestException $e) {
                self::assertSame(ErrorCode::ASYNC_ORDER_REQUIRED, $e->errorCode());
            }

            self::assertSame(self::REQUEST_ID, $this->orders->createAsync($order, $options)['request_id']);
        }

        self::assertCount(4, $this->transport->requests());
    }

    public function testAnOrderGoesOnToCreateAsyncWithItsKeyAfterACreateThatGotNoAnswer(): void
    {
        $order = LineOrder::forBundle(42, 1024);
        $options = new RequestOptions(idempotencyKey: '5f0c2b0e-1d1c-4f6e-9a57-0d2f5a3f8b11');
        $this->transport->push(
            TransportException::noAnswer('timeout', true),
            FakeTransport::json(['ack' => 'fail', 'reason' => 'Use /line/create_async', 'code' => ErrorCode::ASYNC_ORDER_REQUIRED], 400),
            FakeTransport::json(['ack' => 'success', 'request_id' => self::REQUEST_ID]),
        );

        try {
            $this->orders->create($order, $options);
            self::fail('Expected a TransportException');
        } catch (TransportException $e) {
            self::assertFalse($e->certainlyNotPerformed());
        }

        try {
            // The same order sent again with its key, and only now the server says which call orders it.
            $this->orders->create($order, $options);
            self::fail('Expected an InvalidRequestException');
        } catch (InvalidRequestException $e) {
            self::assertSame(ErrorCode::ASYNC_ORDER_REQUIRED, $e->errorCode());
        }

        $this->orders->createAsync($order, $options);
        self::assertCount(3, $this->transport->requests());
    }

    public function testAnotherOrderWithTheKeyIsRefusedWhicheverCallCarriesIt(): void
    {
        $options = new RequestOptions(idempotencyKey: '5f0c2b0e-1d1c-4f6e-9a57-0d2f5a3f8b11');
        $this->transport->push(FakeTransport::json(['ack' => 'success', 'sim_card' => ['iccid' => '8910300000005211234', 'lpa_code' => 'LPA:1$a$b']]));
        $this->orders->create(LineOrder::forBundle(42, 1024), $options);

        $anotherOrder = LineOrder::forBundle(43, 1024);
        foreach ([
            'createAsync()' => fn (): ApiResponse => $this->orders->createAsync($anotherOrder, $options),
            'create()'      => fn (): ApiResponse => $this->orders->create($anotherOrder, $options),
        ] as $call => $send) {
            try {
                $send();
                self::fail('Expected an InvalidArgumentException from ' . $call);
            } catch (InvalidArgumentException) {
                self::assertCount(1, $this->transport->requests());
            }
        }
    }

    public function testRequestAsksAboutTheOrder(): void
    {
        $this->transport->push(self::state('processing'));

        $response = $this->orders->status(self::REQUEST_ID);

        $request = $this->transport->requests()[0];
        self::assertSame('GET', $request->method);
        self::assertSame('https://api.test/api/v2/request/' . self::REQUEST_ID, $request->url);
        self::assertSame('processing', $response['status']);
        self::assertNull($response['result']);
    }

    public function testWaitingReturnsAtOnceWhenTheOrderIsCompleted(): void
    {
        $this->transport->push(self::state('completed'));

        $response = $this->orders->waitUntilCompleted(self::REQUEST_ID);

        self::assertSame('completed', $response['status']);
        self::assertSame([], $this->sleeper->slept);
        self::assertCount(1, $this->transport->requests());
    }

    public function testWaitingAsksAgainUntilTheOrderIsCompleted(): void
    {
        $this->transport->push(self::state('processing'), self::state('processing'), self::state('completed'));

        $response = $this->orders->waitUntilCompleted(self::REQUEST_ID, 60.0, 5.0);

        self::assertIsArray($response['result']);
        self::assertSame([5.0, 5.0], $this->sleeper->slept);
        self::assertCount(3, $this->transport->requests());
    }

    /** The answer about an order the server has given up, as the API documentation describes it. */
    private static function failed(): Response
    {
        return FakeTransport::json([
            'ack'        => 'success',
            'request_id' => self::REQUEST_ID,
            'status'     => 'failed',
            'result'     => [
                'ack'    => 'fail',
                'reason' => 'The order could not be completed. The amount charged for it was not returned automatically: contact support and quote request ID ' . self::REQUEST_ID . '.',
                'code'   => 'order_failed',
            ],
        ]);
    }

    public function testWaitingEndsAtOnceWhenTheServerHasGivenTheOrderUp(): void
    {
        $this->transport->push(self::state('processing'), self::failed());

        try {
            $this->orders->waitUntilCompleted(self::REQUEST_ID, 60.0, 5.0);
            self::fail('Expected an OrderFailedException');
        } catch (OrderFailedException $e) {
            self::assertSame(self::REQUEST_ID, $e->orderRequestId());
            self::assertSame(ErrorCode::ORDER_FAILED, $e->errorCode());
            self::assertStringContainsString('was not returned automatically', $e->reason());
            self::assertStringContainsString($e->reason(), $e->getMessage());
            self::assertSame('failed', $e->lastResponse()['status']);
            // The order was charged when it was placed: never "nothing was done".
            self::assertFalse($e->certainlyNotPerformed());
            // One pause before the second question, and no question after the answer "failed".
            self::assertSame([5.0], $this->sleeper->slept);
            self::assertCount(2, $this->transport->requests());
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function failedOrdersWithoutAReason(): iterable
    {
        yield 'a result of null' => [['result' => null]];
        // The warning for a field that is not there must not come in the way of the exception.
        yield 'no result at all' => [[]];
    }

    /** @param array<string, mixed> $result */
    #[DataProvider('failedOrdersWithoutAReason')]
    public function testAFailedOrderWithoutAReasonStillSaysWhatToDo(array $result): void
    {
        $this->transport->push(FakeTransport::json(['ack' => 'success', 'request_id' => self::REQUEST_ID, 'status' => 'failed'] + $result));

        try {
            WarningsAsExceptions::run(fn (): ApiResponse => $this->orders->waitUntilCompleted(self::REQUEST_ID));
            self::fail('Expected an OrderFailedException');
        } catch (OrderFailedException $e) {
            self::assertNull($e->errorCode());
            self::assertStringContainsString('Do not place the order again', $e->reason());
            self::assertStringContainsString(self::REQUEST_ID, $e->getMessage());
        }
    }

    public function testStatusGivesAFailedOrderAsAnAnswerNotAsAnException(): void
    {
        $this->transport->push(self::failed());

        $answer = $this->orders->status(self::REQUEST_ID);

        self::assertSame('failed', $answer['status']);
        self::assertIsArray($answer['result']);
        self::assertSame('order_failed', $answer['result']['code']);
    }

    public function testWaitingGivesUpWithTheRequestIdAndTheLastAnswer(): void
    {
        $this->transport->push(self::state('processing'), self::state('processing'), self::state('processing'), self::state('processing'));

        try {
            $this->orders->waitUntilCompleted(self::REQUEST_ID, 10.0, 4.0);
            self::fail('Expected a OrderPendingException');
        } catch (OrderPendingException $e) {
            self::assertSame(self::REQUEST_ID, $e->orderRequestId());
            self::assertSame('processing', $e->lastResponse()['status']);
            self::assertStringContainsString(self::REQUEST_ID, $e->getMessage());
            // 0 s, 4 s, 8 s: a fourth question would come at 12 s, past the 10 allowed.
            self::assertSame([4.0, 4.0], $this->sleeper->slept);
            self::assertCount(3, $this->transport->requests());
        }
    }

    public function testAnUnknownRequestEndsTheWaiting(): void
    {
        $this->transport->push(
            self::state('processing'),
            FakeTransport::json(['ack' => 'fail', 'message' => 'The request ID does not found.', 'code' => ErrorCode::REQUEST_NOT_FOUND], 404),
        );

        $this->expectException(NotFoundException::class);

        $this->orders->waitUntilCompleted(self::REQUEST_ID);
    }

    /**
     * @return iterable<string, array{\Closure(OrdersService): mixed}>
     */
    public static function wrongArguments(): iterable
    {
        yield 'synchronous order without a refill' => [static fn (OrdersService $o): mixed => $o->create(LineOrder::forBundle(42))];
        yield 'request id is not a uuid' => [static fn (OrdersService $o): mixed => $o->status('42')];
        yield 'request id with a path in it' => [static fn (OrdersService $o): mixed => $o->status('../lines')];
        yield 'wait: request id' => [static fn (OrdersService $o): mixed => $o->waitUntilCompleted('')];
        yield 'wait: timeout 0' => [static fn (OrdersService $o): mixed => $o->waitUntilCompleted(self::REQUEST_ID, 0.0)];
        yield 'wait: endless timeout' => [static fn (OrdersService $o): mixed => $o->waitUntilCompleted(self::REQUEST_ID, INF)];
        yield 'wait: interval under a second' => [static fn (OrdersService $o): mixed => $o->waitUntilCompleted(self::REQUEST_ID, 60.0, 0.5)];
    }

    /**
     * @param \Closure(OrdersService): mixed $call
     */
    #[DataProvider('wrongArguments')]
    public function testWrongArgumentsAreRefusedBeforeAnyRequest(\Closure $call): void
    {
        try {
            $call($this->orders);
            self::fail('Expected an InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::assertSame([], $this->transport->requests());
        }
    }

    public function testWaitingThroughTheFakeDoesNotReallyWait(): void
    {
        $transport = (new FakeTransport())->push(self::state('processing'), self::state('processing'), self::state('completed'));
        $started = microtime(true);

        $response = Esimba::fake($transport)->orders()->waitUntilCompleted(self::REQUEST_ID, 60.0, 20.0);

        self::assertSame('completed', $response['status']);
        self::assertLessThan(5.0, microtime(true) - $started);
    }

    public function testEachQuestionGetsNoLongerThanIsLeftOfTheWait(): void
    {
        $this->transport->push(self::state('processing'), self::state('processing'), self::state('completed'));

        $this->orders->waitUntilCompleted(self::REQUEST_ID, 10.0, 4.0);

        // Asked at 0, 4 and 8 seconds of the 10 allowed; the configured timeout of a request is 30.
        $timeouts = $this->transport->timeouts();
        self::assertCount(3, $timeouts);
        self::assertEqualsWithDelta(10.0, $timeouts[0], 0.5);
        self::assertEqualsWithDelta(6.0, $timeouts[1], 0.5);
        self::assertEqualsWithDelta(2.0, $timeouts[2], 0.5);
        self::assertLessThanOrEqual(10.0, $timeouts[0]);
    }

    public function testAWaitLongerThanARequestMayTakeKeepsTheRequestsOwnTimeout(): void
    {
        $this->transport->push(self::state('completed'));

        $this->orders->waitUntilCompleted(self::REQUEST_ID, 300.0);

        self::assertSame([30.0], $this->transport->timeouts());
    }

    public function testAnswersThatWereSlowToComeCountAsWaiting(): void
    {
        // The clock is read when the wait starts, before the question and after its answer: the answer took 40 seconds.
        $readings = [0.0, 0.0, 40.0];
        $orders = new OrdersService($this->sender, $this->sleeper, static function () use (&$readings): float {
            return count($readings) > 1 ? (float) array_shift($readings) : $readings[0];
        });
        $this->transport->push(self::state('processing'), self::state('completed'));

        try {
            $orders->waitUntilCompleted(self::REQUEST_ID, 30.0, 3.0);
            self::fail('Expected a OrderPendingException');
        } catch (OrderPendingException $e) {
            self::assertStringContainsString('40 seconds', $e->getMessage());
            self::assertSame([], $this->sleeper->slept);
            self::assertCount(1, $this->transport->requests());
        }
    }

    public function testAnAnswerWithoutAStatusIsStillWaitedFor(): void
    {
        $this->transport->push(FakeTransport::json(['ack' => 'success', 'request_id' => self::REQUEST_ID]), self::state('completed'));

        $response = WarningsAsExceptions::run(fn (): ApiResponse => $this->orders->waitUntilCompleted(self::REQUEST_ID));

        self::assertSame('completed', $response['status']);
        self::assertCount(2, $this->transport->requests());
    }

    /** @return iterable<string, array{TransportException}> */
    public static function failuresAnotherTryMightPass(): iterable
    {
        yield 'the question cut short to fit the wait' => [TransportException::noAnswer('GET timed out', true)];
        yield 'a connection refused in the last second' => [TransportException::neverSent('connection refused')];
    }

    #[DataProvider('failuresAnotherTryMightPass')]
    public function testAFailureWhenThereIsNoTimeToAskAgainIsToldAsStillPendingWithTheFailureAsItsCause(TransportException $failure): void
    {
        $this->transport->push(self::state('processing'), $failure);

        try {
            // Asked at 0 and at 3 seconds of the 4 allowed: the second question has a second and does not make it.
            $this->orders->waitUntilCompleted(self::REQUEST_ID, 4.0, 3.0);
            self::fail('Expected an OrderPendingException');
        } catch (OrderPendingException $e) {
            // The last answer known, and what happened to the question after it.
            self::assertSame('processing', $e->lastResponse()['status']);
            self::assertInstanceOf(TransportException::class, $e->getPrevious());
            self::assertSame($failure->getMessage(), $e->getPrevious()->getMessage());
            self::assertEqualsWithDelta(1.0, $this->transport->timeouts()[1], 0.2);
        }
    }

    public function testAFailureAnotherTryWouldNotPassIsNotCalledPendingEvenAtTheEndOfTheWait(): void
    {
        // The same moment as above, but the question did not run out of time: it broke.
        $this->transport->push(self::state('processing'), TransportException::noAnswer('a bug in the transport'));

        try {
            $this->orders->waitUntilCompleted(self::REQUEST_ID, 4.0, 3.0);
            self::fail('Expected a TransportException');
        } catch (TransportException $e) {
            self::assertSame('a bug in the transport', $e->getMessage());
        }
    }

    /** @return iterable<string, array{TransportException}> */
    public static function failuresOfEitherKind(): iterable
    {
        yield 'one another try would not pass' => [TransportException::noAnswer('certificate')];
        // Alone it is the one "still pending" is made of: here only the moment speaks against it.
        yield 'one another try might pass' => [TransportException::noAnswer('timed out', true)];
    }

    #[DataProvider('failuresOfEitherKind')]
    public function testANetworkFailureWithTimeStillLeftIsANetworkFailure(TransportException $failure): void
    {
        // Three of them: a failure that might pass is asked again by the sender before it is given up.
        $this->transport->push(self::state('processing'), $failure, $failure, $failure);

        $this->expectException(TransportException::class);

        $this->orders->waitUntilCompleted(self::REQUEST_ID, 60.0, 3.0);
    }

    #[DataProvider('failuresOfEitherKind')]
    public function testAFirstQuestionThatFailsIsNotCalledPending(TransportException $failure): void
    {
        $this->transport->push($failure, $failure, $failure);

        $this->expectException(TransportException::class);

        // Nothing is known about the order yet: there is no "last answer" to report.
        $this->orders->waitUntilCompleted(self::REQUEST_ID, 2.0, 3.0);
    }
}
