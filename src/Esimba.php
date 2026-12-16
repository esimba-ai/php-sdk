<?php

declare(strict_types=1);

namespace Esimba\Sdk;

use Esimba\Sdk\Http\CurlTransport;
use Esimba\Sdk\Http\ErrorParser;
use Esimba\Sdk\Http\RequestSender;
use Esimba\Sdk\Http\RetryPolicy;
use Esimba\Sdk\Http\Transport;
use Esimba\Sdk\Http\UsleepSleeper;
use Esimba\Sdk\Services\AccountService;
use Esimba\Sdk\Testing\FakeTransport;
use Psr\Log\LoggerInterface;

/**
 * Entry point of the SDK: one object per partner account.
 *
 *     $esimba = new Esimba(new Config('https://myaccount.esimba.ai/api/v2', $apiKey, $accessToken));
 *     $balance = $esimba->account()->balance();
 */
final class Esimba
{
    public const string VERSION = '0.1.0';

    private readonly RequestSender $sender;

    private ?AccountService $account = null;

    /**
     * @param Transport|null       $transport how requests are sent; curl by default, Psr18Transport for your own HTTP client
     * @param LoggerInterface|null $logger    gets one record per request: route, status, request id, time; never keys or bodies
     */
    public function __construct(Config $config, ?Transport $transport = null, ?LoggerInterface $logger = null)
    {
        $this->sender = new RequestSender(
            $config,
            $transport ?? new CurlTransport(),
            new RetryPolicy($config->retries),
            new UsleepSleeper(),
            new ErrorParser(),
            $logger,
        );
    }

    /**
     * An SDK for your tests: no network, answers come from the FakeTransport, nothing is retried.
     *
     *     $transport = (new FakeTransport())->push(FakeTransport::json(['ack' => 'success', 'account_balance' => 10]));
     *     $esimba = Esimba::fake($transport);
     */
    public static function fake(FakeTransport $transport): self
    {
        return new self(new Config('https://sdk.invalid/api/v2', 'fake-api-key', 'fake-access-token', retries: 0), $transport);
    }

    public function account(): AccountService
    {
        return $this->account ??= new AccountService($this->sender);
    }
}
