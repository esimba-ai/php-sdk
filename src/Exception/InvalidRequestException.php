<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * The request itself is wrong: a parameter, the body, the amount. Repeating it unchanged will not help.
 */
final class InvalidRequestException extends ApiException
{
}
