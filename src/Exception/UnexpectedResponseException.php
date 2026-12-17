<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * The server answered with success, but not with what the call is answered with: a body that is
 * not JSON, a list without its page of records or without the number of its last page, or an
 * answer to a call that charges without "ack": "success".
 *
 * It is not a refusal, so a catch written for an ApiException does not take it for one. After an
 * order or a refill the outcome is unknown: the server may well have carried the call out and the
 * answer was lost or changed on the way. Look at the account's lines and transactions before
 * ordering again.
 */
final class UnexpectedResponseException extends ResponseException
{
}
