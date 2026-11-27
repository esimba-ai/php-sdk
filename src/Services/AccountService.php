<?php

declare(strict_types=1);

namespace Esimba\Sdk\Services;

use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Http\RequestSender;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\Response\ApiResponse;

/**
 * The partner account itself: its balance.
 */
final class AccountService
{
    /**
     * @internal use Esimba::account()
     */
    public function __construct(private readonly RequestSender $sender)
    {
    }

    /**
     * Current balance of the account. `GET /account_balance`
     *
     * @throws EsimbaException
     */
    public function balance(?RequestOptions $options = null): ApiResponse
    {
        return $this->sender->get('account_balance', [], $options);
    }
}
