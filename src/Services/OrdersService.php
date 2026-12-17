<?php

declare(strict_types=1);

namespace Esimba\Sdk\Services;

use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Exception\OrderFailedException;
use Esimba\Sdk\Exception\OrderPendingException;
use Esimba\Sdk\Exception\TransportException;
use Esimba\Sdk\Http\RequestSender;
use Esimba\Sdk\Http\Sleeper;
use Esimba\Sdk\LineOrder;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\Response\ApiResponse;

/**
 * Ordering new lines.
 *
 * Some bundles are ordered with create() and answered at once, others only with createAsync(),
 * which answers with a request id to ask about later; the server refuses the wrong one with the
 * codes async_order_required and sync_order_required. An order refused with async_order_required
 * was certainly not placed and goes to createAsync() with the same key. To a key of your own both
 * calls are one: a job that tries create() and then createAsync() may be run again with its key.
 *
 * Both calls charge the account and carry an Idempotency-Key (unless idempotency is off in the
 * config and no key is given). The SDK waits at least 90 seconds for them (the server may be
 * waiting for a card payment), so their place is a queue job or a console command rather than a
 * web request; give the job more time than that, or the queue runs it a second time while the
 * first is still waiting. They are sent again by themselves only when the first try certainly
 * did not start.
 *
 * Without a key of your own every call gets a new one, so a job that is run again places a second
 * order. Make the key with Esimba::newIdempotencyKey(), save it with your record of the order
 * before the call and pass it in RequestOptions; one key for one order.
 *
 * When a call fails, `$e->certainlyNotPerformed()` tells whether the order may simply be made
 * again. When it is false the order may have gone through: look at the account's lines and
 * transactions first. Repeating the call with the same key is safe when the first try ended well
 * (the server answers with its result, for 24 hours) and for about half a minute while it is still running (the
 * server answers idempotency_conflict). A first try that failed half-way, or one that runs longer,
 * is carried out again. The key the failed call went with is in the exception:
 * `$e->idempotencyKey()`.
 */
final class OrdersService
{
    private const string STATUS_COMPLETED = 'completed';

    private const string STATUS_FAILED = 'failed';

    /** What a key of the caller's own names here: the order, whichever of the two calls carries it. */
    private const string NAMED_BY_KEY = 'order';

    /**
     * @internal use Esimba::orders()
     *
     * @param (\Closure(): float)|null $clock the time in seconds, read to tell how long was waited; replaced in tests
     */
    public function __construct(
        private readonly RequestSender $sender,
        private readonly Sleeper $sleeper,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * Orders lines and waits for them. `POST /line/create`
     *
     * The answer has two shapes: for one line `['sim_card']` is the line (`iccid`, `lpa_code`),
     * for several it is a list of them.
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function create(LineOrder $order, ?RequestOptions $options = null): ApiResponse
    {
        if (! array_key_exists('refill_mb', $order->toArray())) {
            throw new InvalidArgumentException('refillMb is required for create(); only createAsync() takes an order without it');
        }

        return $this->sender->post('line/create', $order->toArray(), $options, acceptsIdempotencyKey: true, namedByKey: self::NAMED_BY_KEY);
    }

    /**
     * Places an order that is carried out later; the account is charged at once.
     * `POST /line/create_async`
     *
     * The answer holds `['request_id']`, the id of the order: pass it to waitUntilCompleted() or status().
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function createAsync(LineOrder $order, ?RequestOptions $options = null): ApiResponse
    {
        return $this->sender->post('line/create_async', $order->toArray(), $options, acceptsIdempotencyKey: true, namedByKey: self::NAMED_BY_KEY);
    }

    /**
     * Where an asynchronous order stands. `GET /request/{requestId}`
     *
     * `['status']` is "processing", "completed" or "failed". When completed, the lines are in
     * `['result']['sim_cards']`. When failed, `['result']` holds the error (`ack`, `reason`, `code`):
     * the order was charged and is not refunded by itself, so it is not placed again from code but
     * taken to support with its id. This method gives a failed order as an answer, not as an
     * exception: waitUntilCompleted() is the one that throws.
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function status(string $orderRequestId, ?RequestOptions $options = null): ApiResponse
    {
        return $this->ask($orderRequestId, $options, null);
    }

    /**
     * Asks about an asynchronous order every $interval seconds until it is completed, and
     * returns that answer.
     *
     * @param float $timeout  seconds to wait in all, to within a second; a question that is slow to be answered
     *                        is cut short to fit
     * @param float $interval seconds between the questions, 1 or more; each is one request against the per-minute limit
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws OrderFailedException  when the server has given the order up (the status "failed"): at once,
     *                                 without waiting out the time. The order was charged; see the exception
     * @throws OrderPendingException when the order is still being processed after $timeout seconds. Also when the
     *                                 last question got no answer and there was no time left for another: the
     *                                 last answer known is "processing", and what happened to that question (a
     *                                 timeout, no connection) is in getPrevious()
     * @throws EsimbaException         when a question itself fails. The server answers any trouble of its own
     *                                 with "request not found", so a NotFoundException in the middle of waiting
     *                                 does not mean the order is gone: ask again with status()
     */
    public function waitUntilCompleted(string $orderRequestId, float $timeout = 60.0, float $interval = 3.0, ?RequestOptions $options = null): ApiResponse
    {
        self::orderRequestId($orderRequestId);
        if (! is_finite($timeout) || $timeout <= 0) {
            throw new InvalidArgumentException('timeout must be a finite number greater than zero');
        }
        if (! is_finite($interval) || $interval < 1) {
            throw new InvalidArgumentException('interval must be 1 second or more');
        }

        $now = $this->clock ?? static fn (): float => microtime(true);
        $started = $now();
        $slept = 0.0;
        $last = null;

        while (true) {
            // Whichever is larger: the time that really passed (slow answers count) or the time asked to sleep.
            $waited = max($now() - $started, $slept);
            try {
                // A question gets no longer than is left of the wait, its retries included.
                $response = $this->ask($orderRequestId, $options, max(0.0, $timeout - $waited));
            } catch (TransportException $e) {
                $waited = max($now() - $started, $slept);
                if ($last !== null && $e->isRetryable() && $waited + $interval > $timeout) {
                    // The wait is over, there is no time to ask again, and the last answer known says
                    // "processing": that is what the caller is told, with this failure as its cause.
                    // Mostly it is the question cut short to fit the wait; a connection refused in the
                    // last seconds ends here too. A failure another try would not pass (a bad
                    // certificate, a broken transport) is told as itself.
                    throw new OrderPendingException($orderRequestId, $last, $waited, $e);
                }

                throw $e;
            }
            // An answer without a status is one the order is still waited for with.
            $status = $response['status'] ?? null;
            if ($status === self::STATUS_COMPLETED) {
                return $response;
            }
            if ($status === self::STATUS_FAILED) {
                // The server has given the order up and says to stop asking: more questions would
                // only end as "still pending", which is not what happened.
                throw new OrderFailedException($orderRequestId, $response);
            }
            $last = $response;

            $waited = max($now() - $started, $slept);
            if ($waited + $interval > $timeout) {
                throw new OrderPendingException($orderRequestId, $response, $waited);
            }

            $this->sleeper->sleep($interval);
            $slept += $interval;
        }
    }

    private function ask(string $orderRequestId, ?RequestOptions $options, ?float $within): ApiResponse
    {
        return $this->sender->get(RequestSender::path('request/%s', self::orderRequestId($orderRequestId)), [], $options, $within);
    }

    private static function orderRequestId(string $orderRequestId): string
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $orderRequestId) !== 1) {
            throw new InvalidArgumentException('orderRequestId must be the UUID an asynchronous order answered with');
        }

        return $orderRequestId;
    }
}
