<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * The line is in a state that does not allow the action: blocked, not refillable, refund in progress.
 */
final class LineStateException extends ApiException
{
}
