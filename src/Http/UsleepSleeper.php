<?php

declare(strict_types=1);

namespace Esimba\Sdk\Http;

/**
 * @internal
 */
final class UsleepSleeper implements Sleeper
{
    public function sleep(float $seconds): void
    {
        if ($seconds > 0) {
            usleep((int) round($seconds * 1_000_000));
        }
    }
}
