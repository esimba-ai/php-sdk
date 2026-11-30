<?php

declare(strict_types=1);

namespace Esimba\Sdk;

use Esimba\Sdk\Http\CatalogueCache;
use Esimba\Sdk\Http\CurlTransport;
use Esimba\Sdk\Http\ErrorParser;
use Esimba\Sdk\Http\RequestSender;
use Esimba\Sdk\Http\RetryPolicy;
use Esimba\Sdk\Http\Sleeper;
use Esimba\Sdk\Http\Transport;
use Esimba\Sdk\Http\UsleepSleeper;
use Esimba\Sdk\Services\AccountService;
use Esimba\Sdk\Services\BundlesService;
use Esimba\Sdk\Services\LinesService;
use Esimba\Sdk\Services\OrdersService;
use Esimba\Sdk\Services\RefundsService;
use Esimba\Sdk\Services\SandboxService;
use Esimba\Sdk\Testing\FakeTransport;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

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

    private readonly CatalogueCache $catalogueCache;

    private ?AccountService $account = null;

    private ?BundlesService $bundles = null;

    private ?LinesService $lines = null;

    private ?OrdersService $orders = null;

    private ?RefundsService $refunds = null;

    private ?SandboxService $sandbox = null;

    private Sleeper $sleeper;

    /**
     * @param Transport|null       $transport how requests are sent; curl by default, Psr18Transport for your own HTTP client
     * @param LoggerInterface|null $logger    gets one record per request: route, status, request id, time; never keys or bodies
     * @param CacheInterface|null  $cache     where catalogue answers (bundles, countries and the like) are kept for
     *                                        Config::$cacheTtl seconds; without it nothing is cached
     */
    public function __construct(Config $config, ?Transport $transport = null, ?LoggerInterface $logger = null, ?CacheInterface $cache = null)
    {
        $this->catalogueCache = new CatalogueCache($cache, $config);
        $this->sleeper = new UsleepSleeper();
        $this->sender = new RequestSender(
            $config,
            $transport ?? new CurlTransport(),
            new RetryPolicy($config->retries),
            $this->sleeper,
            new ErrorParser(),
            $logger,
        );
    }

    /**
     * An SDK for your tests: no network, answers come from the FakeTransport, nothing is retried,
     * and waiting for an asynchronous order does not really wait.
     *
     *     $transport = (new FakeTransport())->push(FakeTransport::json(['ack' => 'success', 'account_balance' => 10]));
     *     $esimba = Esimba::fake($transport);
     */
    public static function fake(FakeTransport $transport): self
    {
        $esimba = new self(new Config('https://sdk.invalid/api/v2', 'fake-api-key', 'fake-access-token', retries: 0), $transport);
        $esimba->sleeper = new class () implements Sleeper {
            public function sleep(float $seconds): void
            {
            }
        };

        return $esimba;
    }

    public function account(): AccountService
    {
        return $this->account ??= new AccountService($this->sender);
    }

    public function bundles(): BundlesService
    {
        return $this->bundles ??= new BundlesService($this->sender, $this->catalogueCache);
    }

    public function lines(): LinesService
    {
        return $this->lines ??= new LinesService($this->sender);
    }

    public function orders(): OrdersService
    {
        return $this->orders ??= new OrdersService($this->sender, $this->sleeper);
    }

    public function refunds(): RefundsService
    {
        return $this->refunds ??= new RefundsService($this->sender);
    }

    /** Calls that only the sandbox server answers. */
    public function sandbox(): SandboxService
    {
        return $this->sandbox ??= new SandboxService($this->sender);
    }
}
