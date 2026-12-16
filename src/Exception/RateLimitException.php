<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * Too many requests; retryAfter() says how long to wait.
 */
final class RateLimitException extends ApiException
{
}
