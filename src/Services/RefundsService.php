<?php

declare(strict_types=1);

namespace Esimba\Sdk\Services;

use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Http\RequestSender;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\Response\ApiResponse;

/**
 * Asking for the money back for lines that were not used.
 */
final class RefundsService
{
    /** The most lines the server takes in one request. */
    private const int MAX_ICCIDS = 100;

    /**
     * @internal use Esimba::refunds()
     */
    public function __construct(private readonly RequestSender $sender)
    {
    }

    /**
     * Files a refund request for lines that were never installed; it is reviewed, not paid at
     * once. `POST /refund`
     *
     * The answer holds `['refund_id']` and `['status']`. A line that is not the account's is
     * refused with line_not_found, a line already in a pending request with
     * refund_already_in_progress, and an account without the right to refunds with a
     * PermissionException (the server answers that one with HTTP 500).
     *
     * @param array<array-key, mixed> $iccids ICCIDs of the lines as strings, 1 to 100, each once
     * @param string                  $reason why, in your words
     *
     * @throws InvalidArgumentException when an argument is wrong; nothing is sent
     * @throws EsimbaException          when the call fails
     */
    public function create(array $iccids, string $reason, ?RequestOptions $options = null): ApiResponse
    {
        if ($iccids === [] || count($iccids) > self::MAX_ICCIDS) {
            throw new InvalidArgumentException('Give 1 to ' . self::MAX_ICCIDS . ' ICCIDs');
        }
        $checked = [];
        foreach ($iccids as $iccid) {
            if (! is_string($iccid)) {
                throw new InvalidArgumentException('Every ICCID must be a string: a number of 19 or 20 digits does not fit an integer');
            }
            $checked[] = Arguments::iccid($iccid);
        }
        if (count(array_unique($checked)) !== count($checked)) {
            throw new InvalidArgumentException('An ICCID is given more than once');
        }
        if (trim($reason) === '') {
            throw new InvalidArgumentException('reason must not be empty');
        }

        // The server takes requests for installed lines only to refuse them, so there is nothing to choose.
        return $this->sender->post('refund', ['iccids' => $checked, 'reason' => $reason, 'installed' => false], $options);
    }
}
