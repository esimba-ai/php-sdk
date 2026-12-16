<?php

declare(strict_types=1);

namespace Esimba\Sdk\Http;

/**
 * Waits between retries. Replaced in tests so that they do not actually wait.
 *
 * @internal
 */
interface Sleeper
{
    public function sleep(float $seconds): void;
}
