<?php

declare(strict_types=1);

namespace Esimba\Sdk\Testing;

/**
 * A FakeTransport was asked for more answers than the test queued. A mistake in the test, not a
 * call that failed: it is neither an EsimbaException nor an EsimbaThrowable, so the code under test
 * does not catch it with the failures it handles, and the test fails as it should.
 */
final class NoAnswerQueuedException extends \LogicException
{
}
