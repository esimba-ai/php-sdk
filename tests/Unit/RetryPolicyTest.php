<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\ErrorCode;
use Esimba\Sdk\Exception\PaymentException;
use Esimba\Sdk\Exception\RateLimitException;
use Esimba\Sdk\Exception\TransportException;
use Esimba\Sdk\Http\Repeat;
use Esimba\Sdk\Http\Response;
use Esimba\Sdk\Http\RetryPolicy;
use PHPUnit\Framework\TestCase;

final class RetryPolicyTest extends TestCase
{
    public function testWhichStatusesAreRepeated(): void
    {
        $policy = new RetryPolicy(3);

        foreach ([429, 500, 502, 503, 504] as $status) {
            self::assertTrue($policy->shouldRetry(1, Repeat::Always, new Response($status), null), (string) $status);
        }
        foreach ([400, 401, 403, 404, 409, 422, 501] as $status) {
            self::assertFalse($policy->shouldRetry(1, Repeat::Always, new Response($status), null), (string) $status);
        }
    }

    public function testAttemptsAreLimited(): void
    {
        $policy = new RetryPolicy(2);

        self::assertTrue($policy->shouldRetry(1, Repeat::Always, new Response(500), null));
        self::assertTrue($policy->shouldRetry(2, Repeat::Always, new Response(500), null));
        self::assertFalse($policy->shouldRetry(3, Repeat::Always, new Response(500), null));
        self::assertFalse((new RetryPolicy(0))->shouldRetry(1, Repeat::Always, new Response(500), null));
    }

    public function testAWaitLongerThanTheBudgetIsNotRepeated(): void
    {
        $policy = new RetryPolicy(3, 1.0, 15.0);

        self::assertTrue($policy->shouldRetry(1, Repeat::Always, new Response(429, ['Retry-After' => '15']), null));
        self::assertFalse($policy->shouldRetry(1, Repeat::Always, new Response(429, ['Retry-After' => '16']), null));
        self::assertFalse($policy->shouldRetry(1, Repeat::Always, new Response(503, ['Retry-After' => '60']), null));
        self::assertTrue($policy->shouldRetry(1, Repeat::Always, new Response(503), null));
    }

    public function testNetworkFailuresFollowTheirOwnFlag(): void
    {
        $policy = new RetryPolicy(3);

        self::assertTrue($policy->shouldRetry(1, Repeat::Always, null, TransportException::noAnswer('timeout', true)));
        self::assertFalse($policy->shouldRetry(1, Repeat::Always, null, TransportException::noAnswer('certificate')));
    }

    public function testAFailureBeforeSendingThatCannotPassIsNotRepeated(): void
    {
        self::assertFalse((new RetryPolicy(3))->shouldRetry(1, Repeat::IfNotStarted, null, TransportException::neverSent('bad proxy name', false)));
    }

    public function testDelayDoublesAndAddsUpToAQuarter(): void
    {
        $none = new RetryPolicy(5, 1.0, 60.0, static fn (): float => 0.0);
        $full = new RetryPolicy(5, 1.0, 60.0, static fn (): float => 1.0);

        self::assertSame([1.0, 2.0, 4.0, 8.0], array_map(static fn (int $a): float => $none->delay($a, null), [1, 2, 3, 4]));
        self::assertSame([1.25, 2.5, 5.0], array_map(static fn (int $a): float => $full->delay($a, null), [1, 2, 3]));
    }

    public function testDelayIsCapped(): void
    {
        $policy = new RetryPolicy(10, 1.0, 10.0, static fn (): float => 1.0);

        self::assertSame(10.0, $policy->delay(8, null));
        self::assertSame(10.0, $policy->delay(1, new Response(429, ['Retry-After' => '3600'])));
    }

    public function testRetryAfterIsReadAsSecondsOrAsADate(): void
    {
        self::assertSame(12.0, RetryPolicy::retryAfter(new Response(429, ['retry-after' => '12'])));
        self::assertNull(RetryPolicy::retryAfter(new Response(429)));
        self::assertNull(RetryPolicy::retryAfter(new Response(429, ['Retry-After' => 'soon'])));
        self::assertSame(0.0, RetryPolicy::retryAfter(new Response(429, ['Retry-After' => 'Wed, 21 Oct 2015 07:28:00 GMT'])));

        $inAMinute = RetryPolicy::retryAfter(new Response(429, ['Retry-After' => gmdate('D, d M Y H:i:s', time() + 60) . ' GMT']));
        self::assertNotNull($inAMinute);
        self::assertEqualsWithDelta(60.0, $inAMinute, 2.0);
    }

    public function testRetryAfterIsNeverLongerThanADay(): void
    {
        self::assertSame(86400.0, RetryPolicy::retryAfter(new Response(429, ['Retry-After' => '1e999'])));
        self::assertSame(86400.0, RetryPolicy::retryAfter(new Response(429, ['Retry-After' => '999999999'])));
        self::assertSame(86400.0, RetryPolicy::retryAfter(new Response(429, ['Retry-After' => gmdate('D, d M Y H:i:s', time() + 10 * 86400) . ' GMT'])));
    }

    public function testAWriteIsRepeatedOnlyWhenTheFirstTryDidNotStart(): void
    {
        $policy = new RetryPolicy(3);
        $limited = new RateLimitException('Too Many Attempts.', ErrorCode::RATE_LIMITED, 429);

        // Turned away before it ran: by the request limit, with its code or with none (an older server).
        self::assertTrue($policy->shouldRetry(1, Repeat::IfNotStarted, new Response(429), null, $limited));
        self::assertTrue($policy->shouldRetry(1, Repeat::IfNotStarted, new Response(429), null, new RateLimitException('Too Many Attempts.', null, 429)));
        self::assertTrue($policy->shouldRetry(1, Repeat::IfNotStarted, null, TransportException::neverSent('no connection')));

        // A 429 that names something the server can refuse after the account was charged, or one
        // whose refusal is not known.
        self::assertFalse($policy->shouldRetry(1, Repeat::IfNotStarted, new Response(429), null, new PaymentException('Card declined', ErrorCode::PAYMENT_FAILED, 429)));
        self::assertFalse($policy->shouldRetry(1, Repeat::IfNotStarted, new Response(429), null));
        // A read does not need to know: it changes nothing.
        self::assertTrue($policy->shouldRetry(1, Repeat::Always, new Response(429), null, new PaymentException('Card declined', ErrorCode::PAYMENT_FAILED, 429)));

        // May have run, or be running still. A 503 too: on a write it can only come from a proxy.
        foreach ([500, 502, 503, 504] as $status) {
            self::assertFalse($policy->shouldRetry(1, Repeat::IfNotStarted, new Response($status), null), (string) $status);
        }
        self::assertFalse($policy->shouldRetry(1, Repeat::IfNotStarted, null, TransportException::noAnswer('timeout', true)));
        self::assertFalse($policy->shouldRetry(1, Repeat::IfNotStarted, new Response(422), null));
        self::assertFalse($policy->shouldRetry(1, Repeat::IfNotStarted, new Response(409), null));

        // The limits of any repeat still hold.
        self::assertFalse($policy->shouldRetry(4, Repeat::IfNotStarted, new Response(429), null, $limited));
        self::assertFalse($policy->shouldRetry(1, Repeat::IfNotStarted, new Response(429, ['Retry-After' => '60']), null, $limited));
    }
}
