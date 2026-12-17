<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * The SDK is configured wrongly; thrown before any request is sent. Like a wrong argument, it is
 * not an EsimbaException.
 */
final class ConfigException extends \InvalidArgumentException implements EsimbaThrowable
{
}
