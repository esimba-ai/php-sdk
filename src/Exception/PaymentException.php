<?php

declare(strict_types=1);

namespace Esimba\Sdk\Exception;

/**
 * The order was refused for money reasons: balance, billing protection, payment method.
 */
final class PaymentException extends ApiException
{
}
