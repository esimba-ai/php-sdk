<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * An argument of a call is wrong; thrown before any request is sent. A mistake in the calling
 * code, so it is not an EsimbaException: a catch written for calls that fail does not swallow it.
 */
final class InvalidArgumentException extends \InvalidArgumentException implements EsimbaThrowable
{
}
