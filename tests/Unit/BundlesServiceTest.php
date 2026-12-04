<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\BundleType;
use Esimba\Sdk\Config;
use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\NotFoundException;
use Esimba\Sdk\Exception\ServerException;
use Esimba\Sdk\Http\Response;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\Testing\FakeTransport;
use Esimba\Sdk\Tests\Unit\Support\ArrayCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class BundlesServiceTest extends TestCase
{
    private FakeTransport $transport;

    private ArrayCache $cache;

    protected function setUp(): void
    {
        $this->transport = new FakeTransport();
        $this->cache = new ArrayCache();
    }

    private function esimba(bool $withCache = false, string $apiKey = 'key-1', string $baseUrl = 'https://api.test/api/v2', int $cacheTtl = 3600): Esimba
    {
        return new Esimba(
            new Config($baseUrl, $apiKey, 'token-1', retries: 0, cacheTtl: $cacheTtl),
            $this->transport,
            null,
            $withCache ? $this->cache : null,
        );
    }

    private static function ok(string $mark = 'a'): Response
    {
        return FakeTransport::json(['ack' => 'success', 'mark' => $mark], 200, ['X-Request-Id' => 'req-' . $mark]);
    }

    /**
     * @return iterable<string, array{\Closure(Esimba): mixed, string}>
     */
    public static function routes(): iterable
    {
        yield 'list' => [static fn (Esimba $k): mixed => $k->bundles()->list(), 'https://api.test/api/v2/bundles'];
        yield 'list with async' => [static fn (Esimba $k): mixed => $k->bundles()->list(true), 'https://api.test/api/v2/bundles?with_async=true'];
        yield 'by type' => [static fn (Esimba $k): mixed => $k->bundles()->byType(BundleType::Regional), 'https://api.test/api/v2/bundles/regional'];
        yield 'one' => [static fn (Esimba $k): mixed => $k->bundles()->get(42), 'https://api.test/api/v2/bundles/42'];
        yield 'countries' => [static fn (Esimba $k): mixed => $k->bundles()->countries(), 'https://api.test/api/v2/countries'];
        yield 'regions' => [static fn (Esimba $k): mixed => $k->bundles()->regions(), 'https://api.test/api/v2/regions'];
        yield 'networks' => [static fn (Esimba $k): mixed => $k->bundles()->networkProviders(), 'https://api.test/api/v2/network_providers'];
        yield 'product types' => [static fn (Esimba $k): mixed => $k->bundles()->productTypes(), 'https://api.test/api/v2/product_types'];
        yield 'devices' => [static fn (Esimba $k): mixed => $k->bundles()->esimEnabledDevices(), 'https://api.test/api/v2/esim_enabled_devices'];
    }

    /**
     * @param \Closure(Esimba): mixed $call
     */
    #[DataProvider('routes')]
    public function testEachMethodReadsItsRoute(\Closure $call, string $url): void
    {
        $this->transport->push(self::ok());

        $call($this->esimba());

        $request = $this->transport->requests()[0];
        self::assertSame('GET', $request->method);
        self::assertSame($url, $request->url);
    }

    public function testEveryBundleTypeTheServerKnowsIsThere(): void
    {
        self::assertSame(
            ['country', 'regional', 'global', 'lifetime', 'physical', 'unlimited'],
            array_map(static fn (BundleType $type): string => $type->value, BundleType::cases()),
        );
    }

    public function testBundleIdMustBePositive(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->esimba()->bundles()->get(0);
    }

    public function testTheAnswerComesAsTheServerSentIt(): void
    {
        $this->transport->push(FakeTransport::json(['ack' => 'success', 'countries' => ['1' => 'Afghanistan', '252' => 'Saint Barthélemy']]));

        $response = $this->esimba()->bundles()->countries();

        self::assertSame([1 => 'Afghanistan', 252 => 'Saint Barthélemy'], $response['countries']);
        self::assertFalse($response->isFromCache());
    }

    public function testWithoutACacheEveryCallGoesToTheServer(): void
    {
        $this->transport->push(self::ok('a'), self::ok('b'));
        $esimba = $this->esimba();

        self::assertSame('a', $esimba->bundles()->list()['mark']);
        self::assertSame('b', $esimba->bundles()->list()['mark']);
        self::assertCount(2, $this->transport->requests());
    }

    public function testTheSecondCallIsAnsweredFromTheCache(): void
    {
        $this->transport->push(self::ok('a'));
        $esimba = $this->esimba(withCache: true, cacheTtl: 600);

        $first = $esimba->bundles()->list();
        $second = $esimba->bundles()->list();

        self::assertCount(1, $this->transport->requests());
        self::assertFalse($first->isFromCache());
        self::assertTrue($second->isFromCache());
        self::assertSame($first->toArray(), $second->toArray());
        self::assertSame('req-a', $second->requestId());
        self::assertSame(200, $second->httpStatus());
        self::assertSame([600], array_values($this->cache->ttls));
    }

    public function testCacheKeysFitWhatEveryCacheAccepts(): void
    {
        $this->transport->push(self::ok());

        $this->esimba(withCache: true)->bundles()->byType(BundleType::Country);

        $key = array_key_first($this->cache->values);
        self::assertIsString($key);
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_.]{1,64}\z/', $key);
        self::assertStringNotContainsString('key-1', $key);
    }

    public function testDifferentCallsDoNotShareAnEntry(): void
    {
        $this->transport->push(self::ok('plain'), self::ok('async'), self::ok('one'), self::ok('two'));
        $bundles = $this->esimba(withCache: true)->bundles();

        self::assertSame('plain', $bundles->list()['mark']);
        self::assertSame('async', $bundles->list(true)['mark']);
        self::assertSame('one', $bundles->get(1)['mark']);
        self::assertSame('two', $bundles->get(2)['mark']);
        self::assertSame('async', $bundles->list(true)['mark']);
        self::assertCount(4, $this->transport->requests());
    }

    public function testPartnersAndServersDoNotShareAnEntry(): void
    {
        $this->transport->push(self::ok('first'), self::ok('other key'), self::ok('other host'));

        self::assertSame('first', $this->esimba(withCache: true)->bundles()->countries()['mark']);
        self::assertSame('other key', $this->esimba(withCache: true, apiKey: 'key-2')->bundles()->countries()['mark']);
        self::assertSame('other host', $this->esimba(withCache: true, baseUrl: 'https://other.test/api/v2')->bundles()->countries()['mark']);
        self::assertSame('first', $this->esimba(withCache: true)->bundles()->countries()['mark']);
        self::assertCount(3, $this->transport->requests());
    }

    public function testFreshReadsFromTheServerAndReplacesTheEntry(): void
    {
        $this->transport->push(self::ok('old'), self::ok('new'));
        $bundles = $this->esimba(withCache: true)->bundles();

        $bundles->regions();
        $fresh = $bundles->regions(new RequestOptions(fresh: true));
        $after = $bundles->regions();

        self::assertSame('new', $fresh['mark']);
        self::assertFalse($fresh->isFromCache());
        self::assertSame('new', $after['mark']);
        self::assertTrue($after->isFromCache());
        self::assertCount(2, $this->transport->requests());
    }

    public function testARefusalIsNotCached(): void
    {
        $this->transport->push(
            FakeTransport::json(['ack' => 'fail', 'message' => 'Bundle not found', 'code' => 'bundle_not_found'], 404),
            FakeTransport::json(['ack' => 'fail', 'message' => 'retry', 'code' => 'temporarily_unavailable'], 503),
            self::ok('later'),
        );
        $bundles = $this->esimba(withCache: true)->bundles();

        try {
            $bundles->get(7);
            self::fail('Expected a NotFoundException');
        } catch (NotFoundException) {
        }
        try {
            $bundles->get(7);
            self::fail('Expected a ServerException');
        } catch (ServerException) {
        }

        self::assertSame([], $this->cache->values);
        self::assertSame('later', $bundles->get(7)['mark']);
    }

    public function testAnAnswerWithoutABodyIsNotCached(): void
    {
        $this->transport->push(new Response(204), new Response(204));
        $bundles = $this->esimba(withCache: true)->bundles();

        self::assertSame([], $bundles->get(9)->toArray());
        $bundles->get(9);

        self::assertSame([], $this->cache->values);
        self::assertCount(2, $this->transport->requests());
    }

    public function testACacheThatFailsDoesNotBreakTheCall(): void
    {
        $this->cache->failing = true;
        $this->transport->push(self::ok('a'), self::ok('b'));
        $bundles = $this->esimba(withCache: true)->bundles();

        self::assertSame('a', $bundles->productTypes()['mark']);
        self::assertSame('b', $bundles->productTypes()['mark']);
    }

    public function testAnEntrySomeoneElseWroteIsIgnored(): void
    {
        $this->transport->push(self::ok('a'), self::ok('b'));
        $bundles = $this->esimba(withCache: true)->bundles();
        $bundles->countries();
        $key = (string) array_key_first($this->cache->values);

        $this->cache->values[$key] = 'not ours';

        $again = $bundles->countries();
        self::assertSame('b', $again['mark']);
        self::assertFalse($again->isFromCache());
    }

    public function testBalanceIsNeverCached(): void
    {
        $this->transport->push(FakeTransport::json(['account_balance' => 10]), FakeTransport::json(['account_balance' => 5]));
        $esimba = $this->esimba(withCache: true);

        self::assertSame(10, $esimba->account()->balance()['account_balance']);
        self::assertSame(5, $esimba->account()->balance()['account_balance']);
        self::assertSame([], $this->cache->values);
    }

    public function testAnIdempotencyKeyIsRefusedWhetherTheCacheAnswersOrNot(): void
    {
        $this->transport->push(self::ok());
        $bundles = $this->esimba(withCache: true)->bundles();
        $options = new RequestOptions(idempotencyKey: '5f0c2b0e-1d1c-4f6e-9a57-0d2f5a3f8b11');
        $bundles->countries();

        foreach ([static fn (): mixed => $bundles->countries($options), static fn (): mixed => $bundles->regions($options)] as $call) {
            try {
                $call();
                self::fail('Expected an InvalidArgumentException');
            } catch (InvalidArgumentException) {
            }
        }

        self::assertCount(1, $this->transport->requests());
    }

    public function testABundleWithoutDetailsIsAnEmptyAnswerWithStatus204(): void
    {
        $this->transport->push(new Response(204));

        $response = $this->esimba()->bundles()->get(9);

        self::assertSame(204, $response->httpStatus());
        self::assertSame([], $response->toArray());
        // Asked about, not read: reading a field that is not there warns.
        self::assertFalse(isset($response['bundle']));
    }
}
