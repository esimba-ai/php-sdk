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
    public const string VERSION = '1.0.0';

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
     * @param LoggerInterface|null $logger    gets one record per try, debug for a success and warning for anything
     *                                        else: method, route, number of the try, status, request id, time,
     *                                        error code and, for a failure, its message (for a refusal, the
     *                                        server's own words); never the keys, a query string or a body as
     *                                        a whole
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
     * A new Idempotency-Key (a random UUID) for an order, a refill or addPlan(). Make it and save
     * it next to your own record of the order before the call, and pass it in
     * `new RequestOptions(idempotencyKey: $key)`: a queue job that is run again then sends the same
     * key, and when the first try ended well the server answers with its result instead of ordering
     * again. The key lowers the chance of a second order and does not rule it out: a first try that
     * failed half-way, or one still running after about half a minute, is carried out again, and
     * the server remembers a key for 24 hours only. So after a failure look at
     * `$e->certainlyNotPerformed()` and, when it is false, at the account's lines and transactions
     * before running the job again. One key is for one order, or for one refill of one line. This
     * object refuses a key it has already sent with another call. It cannot know what another
     * process sent: there the server, which tells keys apart by the kind of call, refuses a key
     * that already went through with another line or another body (idempotency_key_mismatch).
     */
    public static function newIdempotencyKey(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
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
