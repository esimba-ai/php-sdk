<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * Carried by everything the SDK throws on purpose: catching it catches a failed call, a wrong
 * argument, a wrong config, a config given to serialize() and a webhook that was not accepted alike.
 * A FakeTransport with no answer queued is not among them: that is a mistake in a test.
 */
interface EsimbaThrowable extends \Throwable
{
}
