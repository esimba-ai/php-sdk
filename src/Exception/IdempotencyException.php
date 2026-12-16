<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * The Idempotency-Key was refused: malformed, reused with another body, or its first request is still running.
 */
final class IdempotencyException extends ApiException
{
}
