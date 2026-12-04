<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * The Idempotency-Key was refused: malformed, reused for another request, or its first request is still running.
 */
final class IdempotencyException extends ApiException
{
}
