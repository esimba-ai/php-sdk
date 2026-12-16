<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * The bundle cannot be ordered this way or right now: out of stock, archived, wrong order type, over the limit.
 */
final class BundleUnavailableException extends ApiException
{
}
