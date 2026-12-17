<?php

declare(strict_types=1);

namespace Esimba\Sdk\Http;

use Esimba\Sdk\Exception\ApiException;
use Esimba\Sdk\Exception\ResponseException;
use Esimba\Sdk\Exception\TransportException;

/**
 * Decides whether a failed request is sent again and how long to wait first.
 *
 * How far a request may be repeated is told by Repeat: a read after any failure that may pass, a
 * write only when the first try is known not to have started, which is what the failure itself
 * answers with certainlyNotPerformed().
 *
 * @internal
 */
final class RetryPolicy
{
    private const array RETRYABLE_STATUSES = [429, 500, 502, 503, 504];

    /**
     * The only answer that says a write was turned away before it ran: the request limit, checked
     * before the route is reached. A 503 is not here: the API itself gives none on a write, so it
     * would come from a proxy, and a proxy may answer 503 after it has passed the request on. A
     * 500, 502 or 504 says nothing of the kind either: the order may be placed or still running.
     *
     * A 409 idempotency_conflict says another request with the same key is running, and the
     * server guards a running request for a limited time only: a chain of repeats can outlast the
     * guard and be carried out next to the first request.
     */
    private const array NOT_STARTED_STATUSES = [429];

    /** No Retry-After is read as longer than a day: "1e999" must not become an endless wait. */
    private const float RETRY_AFTER_LIMIT = 86400.0;

    /**
     * @param int                   $maxRetries repeats after the first attempt
     * @param float                 $baseDelay  seconds before the first repeat; doubles each time
     * @param float                 $maxDelay   the longest one wait may be; when the server asks for more in
     *                                          Retry-After, the request is not repeated and the caller gets the
     *                                          error with retryAfter() to decide for itself
     * @param (\Closure(): float)|null $random  returns 0..1, the share of extra random wait; replaced in tests
     */
    public function __construct(
        private readonly int $maxRetries = 3,
        private readonly float $baseDelay = 1.0,
        private readonly float $maxDelay = 15.0,
        private readonly ?\Closure $random = null,
    ) {
    }

    /**
     * @param int                    $attempt number of the attempt that has just failed, starting at 1
     * @param Repeat                 $repeat  how far this request may be repeated
     * @param ResponseException|null $refusal what the answer was read as; a write is sent again only when it says
     *                                        that nothing was done
     */
    public function shouldRetry(int $attempt, Repeat $repeat, ?Response $response, ?TransportException $exception, ?ResponseException $refusal = null): bool
    {
        if ($attempt > $this->maxRetries) {
            return false;
        }
        if ($exception !== null) {
            return $exception->isRetryable() && ($repeat === Repeat::Always || $exception->certainlyNotPerformed());
        }
        if ($response === null) {
            return false;
        }

        // Sleeping for a minute inside the caller's own web request helps nobody.
        $asked = self::retryAfter($response);
        if ($asked !== null && $asked > $this->maxDelay) {
            return false;
        }

        if (! in_array($response->status, $repeat === Repeat::Always ? self::RETRYABLE_STATUSES : self::NOT_STARTED_STATUSES, true)) {
            return false;
        }

        // The request limit turns a request away before the route is reached, and its refusal says so.
        // A 429 with a code the server can give later on, after the account was charged, does not.
        return $repeat === Repeat::Always || ($refusal instanceof ApiException && $refusal->certainlyNotPerformed());
    }

    /**
     * Seconds to wait before the next attempt: what the server asked for in Retry-After,
     * otherwise 1, 2, 4… seconds plus up to a quarter on top so that clients do not repeat in step.
     *
     * @param int $attempt number of the attempt that has just failed, starting at 1
     */
    public function delay(int $attempt, ?Response $response): float
    {
        $asked = $response !== null ? self::retryAfter($response) : null;
        if ($asked !== null) {
            return min(max($asked, $this->baseDelay), $this->maxDelay);
        }

        $delay = $this->baseDelay * (2 ** max(0, $attempt - 1));
        $share = $this->random !== null ? ($this->random)() : mt_rand() / mt_getrandmax();

        return min($delay + $delay * 0.25 * max(0.0, min(1.0, $share)), $this->maxDelay);
    }

    /** The Retry-After header in seconds; null when absent or unreadable. */
    public static function retryAfter(Response $response): ?float
    {
        $value = $response->header('Retry-After');
        if ($value === null || $value === '') {
            return null;
        }
        if (is_numeric($value)) {
            return min(self::RETRY_AFTER_LIMIT, max(0.0, (float) $value));
        }

        $time = strtotime($value);

        return $time === false ? null : min(self::RETRY_AFTER_LIMIT, (float) max(0, $time - time()));
    }
}
