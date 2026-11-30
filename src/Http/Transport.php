<?php

declare(strict_types=1);

namespace Esimba\Sdk\Http;

use Esimba\Sdk\Exception\TransportException;

/**
 * Sends one request and returns whatever the server answered, any status included.
 * Retries, headers and error handling live above it, in RequestSender.
 *
 * The request carries the API keys in its headers. An implementation of your own should mark the
 * parameter with #[\SensitiveParameter], as the built-in ones do: the attribute is not inherited
 * from the interface, and without it the keys show up in the stack trace of any exception thrown
 * while sending.
 */
interface Transport
{
    /**
     * @param float $timeout seconds the whole request may take
     *
     * @throws TransportException when no answer was received: TransportException::neverSent() when nothing can
     *                            have left this machine, TransportException::noAnswer() otherwise
     */
    public function send(#[\SensitiveParameter] Request $request, float $timeout): Response;
}
