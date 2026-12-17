<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * A Config, or an Esimba object that holds one, was given to serialize(): that would write the API
 * keys in the open into a queue or a cache. A mistake in the calling code, like a wrong argument.
 */
final class NotSerializableException extends \LogicException implements EsimbaThrowable
{
}
