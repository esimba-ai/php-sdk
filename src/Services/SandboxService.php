<?php

declare(strict_types=1);

namespace Esimba\Sdk\Services;

use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Http\RequestSender;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\Response\ApiResponse;

/**
 * Calls that exist only on the sandbox server, to try out what in real life takes a phone and a
 * trip abroad. On the production server they are answered with a NotFoundException.
 */
final class SandboxService
{
    /** The most megabytes the server takes in one call. */
    private const int MAX_USED_MB = 1_048_576;

    /**
     * @internal use Esimba::sandbox()
     */
    public function __construct(private readonly RequestSender $sender)
    {
    }

    /**
     * Makes a line look as if it had used data, so that its balance, low-data webhook and
     * automatic refill can be tried. `POST /sandbox/line/{iccid}/simulate_usage`
     *
     * `['used_mb']` in the answer is what was really taken off, which may be less than asked
     * when the line had less left.
     *
     * @param int $usedMb megabytes to use up, 1 to 1048576
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function simulateUsage(string $iccid, int $usedMb, ?RequestOptions $options = null): ApiResponse
    {
        if ($usedMb < 1 || $usedMb > self::MAX_USED_MB) {
            throw new InvalidArgumentException('usedMb must be between 1 and ' . self::MAX_USED_MB);
        }

        return $this->sender->post(
            RequestSender::path('sandbox/line/%s/simulate_usage', Arguments::iccid($iccid)),
            ['used_mb' => $usedMb],
            $options,
        );
    }
}
