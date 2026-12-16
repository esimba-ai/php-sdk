<?php

declare(strict_types=1);

namespace Esimba\Sdk\Services;

use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Exception\RequestPendingException;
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
 * codes async_order_required and sync_order_required.
 *
 * Both calls charge the account and carry an Idempotency-Key. The SDK waits at least 90 seconds
 * for them (the server may be waiting for a card payment), so their place is a queue job or a
 * console command rather than a web request. They are sent again by themselves only when the first try certainly
 * did not start. After a timeout or a server failure the error comes to you, because
 * the order may have gone through. Look at the account's lines and transactions first. Repeating
 * the call with the same `idempotencyKey` in RequestOptions is safe only when the first try ended
 * well: the server then answers with its result. A first try that failed half-way, or is still
 * running, is carried out again. The key the failed call went with is in the exception:
 * `$e->idempotencyKey()`.
 */
final class OrdersService
{
    private const string STATUS_COMPLETED = 'completed';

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
     * @throws EsimbaException
     */
    public function create(LineOrder $order, ?RequestOptions $options = null): ApiResponse
    {
        if (! array_key_exists('refill_mb', $order->toArray())) {
            throw new InvalidArgumentException('refillMb is required for create(); only createAsync() takes an order without it');
        }

        return $this->sender->post('line/create', $order->toArray(), $options, acceptsIdempotencyKey: true);
    }

    /**
     * Places an order that is carried out later; the account is charged at once.
     * `POST /line/create_async`
     *
     * The answer holds `['request_id']`: pass it to waitForRequest() or request().
     *
     * @throws EsimbaException
     */
    public function createAsync(LineOrder $order, ?RequestOptions $options = null): ApiResponse
    {
        return $this->sender->post('line/create_async', $order->toArray(), $options, acceptsIdempotencyKey: true);
    }

    /**
     * Where an asynchronous order stands. `GET /request/{requestId}`
     *
     * `['status']` is "processing" or "completed"; when completed, the lines are in
     * `['result']['sim_cards']`.
     *
     * @throws EsimbaException
     */
    public function request(string $requestId, ?RequestOptions $options = null): ApiResponse
    {
        return $this->ask($requestId, $options, null);
    }

    /**
     * Asks about an asynchronous order every $interval seconds until it is completed, and
     * returns that answer.
     *
     * @param float $timeout  seconds to wait in all, to within a second; a question that is slow to be answered
     *                        is cut short to fit
     * @param float $interval seconds between the questions, 1 or more; each is one request against the per-minute limit
     *
     * @throws RequestPendingException when the order is still being processed after $timeout seconds
     * @throws EsimbaException         when a question itself fails. The server answers any trouble of its own
     *                                 with "request not found", so a NotFoundException in the middle of waiting
     *                                 does not mean the order is gone: ask again with request()
     */
    public function waitForRequest(string $requestId, float $timeout = 60.0, float $interval = 3.0, ?RequestOptions $options = null): ApiResponse
    {
        self::requestId($requestId);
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
                $response = $this->ask($requestId, $options, max(0.0, $timeout - $waited));
            } catch (TransportException $e) {
                $waited = max($now() - $started, $slept);
                if ($last !== null && $waited + $interval > $timeout) {
                    // The wait ran out while this question was unanswered: it was cut short to fit, so
                    // this says the order is still pending, not that the network failed.
                    throw new RequestPendingException($requestId, $last, $waited, $e);
                }

                throw $e;
            }
            if ($response['status'] === self::STATUS_COMPLETED) {
                return $response;
            }
            $last = $response;

            $waited = max($now() - $started, $slept);
            if ($waited + $interval > $timeout) {
                throw new RequestPendingException($requestId, $response, $waited);
            }

            $this->sleeper->sleep($interval);
            $slept += $interval;
        }
    }

    private function ask(string $requestId, ?RequestOptions $options, ?float $within): ApiResponse
    {
        return $this->sender->get(RequestSender::path('request/%s', self::requestId($requestId)), [], $options, $within);
    }

    private static function requestId(string $requestId): string
    {
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $requestId) !== 1) {
            throw new InvalidArgumentException('requestId must be the UUID an asynchronous order answered with');
        }

        return $requestId;
    }
}
