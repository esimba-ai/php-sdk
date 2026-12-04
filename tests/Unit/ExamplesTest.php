<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Config;
use Esimba\Sdk\Exception\TransportException;
use Esimba\Sdk\Http\Response;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\Testing\FakeTransport;
use Esimba\Sdk\Tests\Unit\Support\ArrayCache;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What a partner copies first must work: every example runs here against queued answers, and every
 * block of PHP in the README parses.
 */
final class ExamplesTest extends TestCase
{
    private const string ICCID = '8910300000005211234';

    private const string REQUEST_ID = '0b0e7c0a-5d0e-4c53-9d0c-3c1f6c1a2b3c';

    private const string KEY = '4f9c2d1e-8a7b-4c6d-9e0f-1a2b3c4d5e6f';

    public function testEveryExampleIsRunByThisTest(): void
    {
        $files = array_map(basename(...), glob(self::root() . '/examples/*.php') ?: []);
        sort($files);

        self::assertSame([
            'balance.php',
            'bootstrap.php',
            'catalogue-with-cache.php',
            'first-line.php',
            'order-async-and-wait.php',
            'order-sync.php',
            'refill.php',
            'refund.php',
            'testing-without-network.php',
            'webhook-receiver.php',
        ], $files, 'A new example needs a test here; bootstrap.php is the only one that is not run');
    }

    public function testAnExampleIsNeverRunWithTheKeysOfTheEnvironment(): void
    {
        $this->expectException(AssertionFailedError::class);
        $this->expectExceptionMessage('would build the SDK from the environment');

        self::runExample('balance.php', []);
    }

    public function testTheBootstrapOfTheExamplesLeavesNoVariablesInTheExample(): void
    {
        $settings = [
            'ESIMBA_BASE_URL'     => 'https://sdk.invalid/api/v2',
            'ESIMBA_API_KEY'      => 'test-key',
            'ESIMBA_ACCESS_TOKEN' => 'test-token',
        ];
        $saved = [];
        foreach ($settings as $name => $value) {
            $saved[$name] = getenv($name);
            putenv($name . '=' . $value);
        }

        try {
            // As an example takes it: `require` runs bootstrap.php in the example's own scope. Nothing
            // is sent, building the SDK does not touch the network.
            $left = (static function (string $bootstrap): array {
                $cache = new ArrayCache();
                $esimba = require $bootstrap;
                self::assertInstanceOf(Esimba::class, $esimba);

                return array_keys(get_defined_vars());
            })(self::root() . '/examples/bootstrap.php');
        } finally {
            foreach ($saved as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }

        // A variable left behind replaces one of the example's own: order-sync.php makes its key with
        // `$key ??= Esimba::newIdempotencyKey()` and would keep a leftover $key instead.
        sort($left);
        self::assertSame(['bootstrap', 'cache', 'esimba'], $left);
    }

    public function testAnExampleOpenedOverTheWebDoesNothing(): void
    {
        // The examples come with the package. Where the vendor folder can be reached from the web,
        // an example opened by its address must not act with the keys of the server's environment.
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);
        $name = stream_socket_get_name($socket, false);
        self::assertNotFalse($name);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        fclose($socket);

        // Keys are there, as on a server that uses the SDK; the address is one nothing listens on.
        $environment = ['ESIMBA_BASE_URL' => 'https://127.0.0.1:1/api/v2', 'ESIMBA_API_KEY' => 'test-key', 'ESIMBA_ACCESS_TOKEN' => 'test-token'] + getenv();
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', self::root() . '/examples'],
            [['pipe', 'r'], ['file', (string) tempnam(sys_get_temp_dir(), 'sdk'), 'w'], ['file', (string) tempnam(sys_get_temp_dir(), 'sdk'), 'w']],
            $pipes,
            null,
            $environment,
        );
        self::assertIsResource($process);

        try {
            $started = false;
            for ($i = 0; $i < 50 && ! $started; $i++) {
                $probe = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
                if ($probe !== false) {
                    fclose($probe);
                    $started = true;
                } else {
                    usleep(100_000);
                }
            }
            self::assertTrue($started, 'The local test server did not start');

            $answers = [];
            // One that builds the SDK from the keys, and the one that needs no keys and sends nothing.
            foreach (['balance.php', 'testing-without-network.php'] as $example) {
                $curl = curl_init('http://127.0.0.1:' . $port . '/' . $example);
                self::assertNotFalse($curl);
                curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60]);
                $body = curl_exec($curl);
                $answers[$example] = [curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $body];
            }
        } finally {
            proc_terminate($process);
            proc_close($process);
        }

        foreach ($answers as $example => [$status, $body]) {
            self::assertSame(404, $status, $example);
            self::assertSame("The examples run from the command line.\n", $body, $example);
        }
    }

    public function testBalance(): void
    {
        $transport = (new FakeTransport())->push(FakeTransport::json(['ack' => 'success', 'account_balance' => 12.5], 200, ['X-Request-Id' => 'req-1']));

        $output = self::runExample('balance.php', ['esimba' => Esimba::fake($transport)]);

        self::assertStringContainsString('Balance: 12.5', $output);
        self::assertStringContainsString('Request id: req-1', $output);
    }

    public function testBalanceShowsARefusalAndAFailureOfTheNetwork(): void
    {
        $transport = (new FakeTransport())->push(
            FakeTransport::json(['ack' => 'fail', 'error_info' => ['code' => 'unauthenticated', 'message' => 'Wrong keys']], 401),
            TransportException::neverSent('could not connect'),
        );
        $esimba = Esimba::fake($transport);

        self::assertStringContainsString('Code: unauthenticated', self::runExample('balance.php', ['esimba' => $esimba]));
        self::assertStringContainsString('No answer: could not connect', self::runExample('balance.php', ['esimba' => $esimba]));
    }

    public function testCatalogueWithACache(): void
    {
        $bundles = ['ack' => 'success', 'bundles' => [['id' => 1, 'name' => 'Europe 1 GB'], ['id' => 2, 'name' => 'World 5 GB']]];
        $transport = (new FakeTransport())->push(FakeTransport::json($bundles), FakeTransport::json($bundles), FakeTransport::json(['ack' => 'success', 'bundles' => [$bundles['bundles'][0]]]));
        $cache = new ArrayCache();
        $esimba = new Esimba(new Config('https://sdk.invalid/api/v2', 'k', 't', retries: 0), $transport, null, $cache);

        $output = self::runExample('catalogue-with-cache.php', ['esimba' => $esimba, 'cache' => $cache]);

        self::assertStringContainsString("Bundles: 2\nSecond call from the cache: yes\nFresh call from the cache: no\nRegional bundles: 1\n", $output);
        self::assertStringContainsString('#1 Europe 1 GB', $output);
        self::assertCount(3, $transport->requests());
    }

    public function testCatalogueWithoutACacheSaysSo(): void
    {
        $bundles = ['ack' => 'success', 'bundles' => [['id' => 1, 'name' => 'Europe 1 GB']]];
        $transport = (new FakeTransport())->push(FakeTransport::json($bundles), FakeTransport::json($bundles), FakeTransport::json($bundles), FakeTransport::json($bundles));

        $output = self::runExample('catalogue-with-cache.php', ['esimba' => Esimba::fake($transport)]);

        self::assertStringContainsString("No cache given: every call below goes to the server.\nBundles: 1\nSecond call from the cache: no\n", $output);
        self::assertCount(4, $transport->requests());
    }

    public function testCatalogueThatIsRefused(): void
    {
        $transport = (new FakeTransport())->push(FakeTransport::json(['ack' => 'fail', 'error_info' => ['code' => 'unauthenticated', 'message' => 'Wrong keys']], 401));

        self::assertStringContainsString('Failed: ', self::runExample('catalogue-with-cache.php', ['esimba' => Esimba::fake($transport)]));
    }

    /** @return array<string, mixed> */
    private static function catalogueOfTwoBundles(): array
    {
        return ['ack' => 'success', 'bundles' => [
            ['id' => 1, 'name' => 'Europe', 'refills' => [
                ['title' => '1 GB', 'amount_mb' => 1024, 'amount_days' => null, 'price_usd' => 10.25],
                ['title' => '5 GB', 'amount_mb' => 5120, 'amount_days' => null, 'price_usd' => 32.32],
            ]],
            ['id' => 24, 'name' => 'Spain', 'refills' => [
                ['title' => '1 GB / 7 days', 'amount_mb' => 1024, 'amount_days' => 7, 'price_usd' => 1.06],
            ]],
        ]];
    }

    /** @return iterable<string, array{string}> */
    public static function bundleIdsThatAreNotANumber(): iterable
    {
        // The example prints a bundle as "#24": pasted back as it is, it must not order.
        yield 'the id as the example prints it' => ['#24'];
        yield 'a name' => ['spain'];
        yield 'a number with words' => ['24abc'];
        yield 'a negative number' => ['-1'];
    }

    #[DataProvider('bundleIdsThatAreNotANumber')]
    public function testFirstLineOrdersNothingWhenTheBundleIdIsNotANumber(string $argument): void
    {
        // Read as a number such an argument would be 0, and 0 stands for "the first bundle of the
        // catalogue": the example would order a bundle nobody asked for and charge the account.
        $transport = new FakeTransport();

        $output = self::runExample('first-line.php', ['esimba' => Esimba::fake($transport), 'argv' => ['first-line.php', $argument]]);

        self::assertSame("The bundle id must be a whole number\n", $output);
        self::assertSame([], $transport->requests());
    }

    public function testFirstLineTakesTheBundleIdFromTheCommandLine(): void
    {
        $transport = (new FakeTransport())->push(
            FakeTransport::json(self::catalogueOfTwoBundles()),
            FakeTransport::json(['ack' => 'success', 'sim_card' => ['iccid' => self::ICCID, 'lpa_code' => 'LPA:1$smdp.test$CODE']]),
            FakeTransport::json(['ack' => 'success', 'sim_card' => ['iccid' => self::ICCID, 'allowed_usage_kb' => 1048576, 'remaining_usage_kb' => 1048576, 'status' => 'Activated']]),
        );

        $output = self::runExample('first-line.php', ['esimba' => Esimba::fake($transport), 'argv' => ['first-line.php', '24']]);

        self::assertStringStartsWith("Bundle: #24 Spain, 1 GB / 7 days for 1.06 USD\n", $output);
    }

    public function testFirstLine(): void
    {
        $transport = (new FakeTransport())->push(
            FakeTransport::json(self::catalogueOfTwoBundles()),
            FakeTransport::json(['ack' => 'success', 'sim_card' => ['iccid' => self::ICCID, 'lpa_code' => 'LPA:1$smdp.test$CODE']]),
            FakeTransport::json(['ack' => 'success', 'sim_card' => ['iccid' => self::ICCID, 'allowed_usage_kb' => 1048576, 'remaining_usage_kb' => 946176, 'status' => 'Activated']]),
        );

        $output = self::runExample('first-line.php', ['esimba' => Esimba::fake($transport), 'bundleId' => 24, 'key' => self::KEY]);

        self::assertSame(
            "Bundle: #24 Spain, 1 GB / 7 days for 1.06 USD\nICCID: " . self::ICCID . "\nInstall code: LPA:1\$smdp.test\$CODE\nLeft: 924 MB of 1024, status: Activated\n",
            $output,
        );

        // The catalogue, the order of the chosen bundle with its refill and the key, then the line.
        $requests = $transport->requests();
        self::assertCount(3, $requests);
        self::assertStringEndsWith('/bundles', $requests[0]->url);
        $ordered = json_decode((string) $requests[1]->body, true);
        self::assertIsArray($ordered);
        self::assertSame([24, 1024, 7], [$ordered['bundle_id'] ?? null, $ordered['refill_mb'] ?? null, $ordered['refill_days'] ?? null]);
        self::assertSame(self::KEY, $requests[1]->headers['Idempotency-Key'] ?? null);
        self::assertStringEndsWith('/line/' . self::ICCID . '/get_details', $requests[2]->url);
    }

    public function testFirstLineWithoutABundleIdOrdersTheFirstBundleOfTheCatalogue(): void
    {
        $transport = (new FakeTransport())->push(
            FakeTransport::json(self::catalogueOfTwoBundles()),
            FakeTransport::json(['ack' => 'success', 'sim_card' => ['iccid' => self::ICCID, 'lpa_code' => 'LPA:1$smdp.test$CODE']]),
            FakeTransport::json(['ack' => 'success', 'sim_card' => ['iccid' => self::ICCID, 'allowed_usage_kb' => 1048576, 'remaining_usage_kb' => 1048576, 'status' => 'Activated']]),
        );

        $output = self::runExample('first-line.php', ['esimba' => Esimba::fake($transport), 'bundleId' => 0]);

        self::assertStringStartsWith("Bundle: #1 Europe, 1 GB for 10.25 USD\n", $output);
        $ordered = json_decode((string) $transport->requests()[1]->body, true);
        self::assertIsArray($ordered);
        // A bundle sold by megabytes alone is ordered without days.
        self::assertSame([1, 1024], [$ordered['bundle_id'] ?? null, $ordered['refill_mb'] ?? null]);
        self::assertArrayNotHasKey('refill_days', $ordered);
    }

    public function testFirstLineOrdersNothingWhenTheBundleIsNotInTheCatalogueOrTheCatalogueCannotBeRead(): void
    {
        $transport = (new FakeTransport())->push(
            FakeTransport::json(self::catalogueOfTwoBundles()),
            FakeTransport::json(['ack' => 'fail', 'error_info' => ['code' => 'unauthenticated', 'message' => 'Wrong keys']], 401),
        );
        $esimba = Esimba::fake($transport);

        self::assertSame("No such bundle in the catalogue, or it has nothing to order\n", self::runExample('first-line.php', ['esimba' => $esimba, 'bundleId' => 999]));
        self::assertStringStartsWith('Could not read the catalogue: ', self::runExample('first-line.php', ['esimba' => $esimba, 'bundleId' => 1]));
        // Two reads of the catalogue and no order.
        self::assertSame(['GET', 'GET'], array_map(static fn ($request): string => $request->method, $transport->requests()));
    }

    public function testFirstLineTellsAnOrderNotPlacedFromAnUnknownOutcomeAndAnOrderedLineFromAFailedRead(): void
    {
        $transport = (new FakeTransport())->push(
            FakeTransport::json(self::catalogueOfTwoBundles()),
            FakeTransport::json(['ack' => 'fail', 'error_info' => ['code' => 'validation_failed', 'message' => 'Wrong bundle']], 422),
            FakeTransport::json(self::catalogueOfTwoBundles()),
            TransportException::noAnswer('timed out'),
            FakeTransport::json(self::catalogueOfTwoBundles()),
            FakeTransport::json(['ack' => 'success', 'sim_card' => ['iccid' => self::ICCID, 'lpa_code' => 'LPA:1$smdp.test$CODE']]),
            TransportException::noAnswer('timed out'),
        );
        $vars = ['esimba' => Esimba::fake($transport), 'bundleId' => 1, 'key' => self::KEY];

        self::assertStringContainsString('Not ordered: ', self::runExample('first-line.php', $vars));

        $unknown = self::runExample('first-line.php', $vars);
        self::assertStringContainsString('Outcome unknown: ', $unknown);
        self::assertStringContainsString('Key of the call: ' . self::KEY, $unknown);
        self::assertStringNotContainsString('ICCID', $unknown);

        // The order went through and the read after it did not: the line is there all the same.
        $ordered = self::runExample('first-line.php', $vars);
        self::assertStringContainsString('ICCID: ' . self::ICCID, $ordered);
        self::assertStringContainsString('The line is ordered; reading it failed: ', $ordered);
    }

    /** @return iterable<string, array{string, list<string>, string}> */
    public static function argumentsThatAreNotWholeNumbers(): iterable
    {
        yield 'order-sync: a bundle id with a letter in it' => ['order-sync.php', ['2x', '1024'], "The bundle id and the megabytes must be whole numbers\n"];
        yield 'order-sync: megabytes with their unit' => ['order-sync.php', ['24', '100mb'], "The bundle id and the megabytes must be whole numbers\n"];
        yield 'order-async-and-wait: a bundle id with a letter in it' => ['order-async-and-wait.php', ['37x', '7'], "The bundle id and the days must be whole numbers\n"];
        yield 'order-async-and-wait: days with their unit' => ['order-async-and-wait.php', ['372', '7d'], "The bundle id and the days must be whole numbers\n"];
        yield 'refill: megabytes with their unit' => ['refill.php', [self::ICCID, '100mb'], "The megabytes must be a whole number\n"];
    }

    /** @param list<string> $arguments */
    #[DataProvider('argumentsThatAreNotWholeNumbers')]
    public function testAnExampleThatChargesDoesNothingWhenAnArgumentIsNotAWholeNumber(string $example, array $arguments, string $message): void
    {
        // Cut down to the digits it starts with, "2x" is bundle 2 and "100mb" is 100 megabytes: a
        // slip of the hand would order another bundle or another amount and charge the account.
        $transport = new FakeTransport();

        $output = self::runExample($example, ['esimba' => Esimba::fake($transport), 'argv' => [$example, ...$arguments]]);

        self::assertSame($message, $output);
        self::assertSame([], $transport->requests());
    }

    public function testTheExamplesThatChargeTakeTheirNumbersFromTheCommandLine(): void
    {
        $body = static function (FakeTransport $transport, int $index): array {
            $decoded = json_decode((string) $transport->requests()[$index]->body, true);
            self::assertIsArray($decoded);

            return $decoded;
        };

        $sync = (new FakeTransport())->push(FakeTransport::json(['ack' => 'success', 'sim_card' => ['iccid' => self::ICCID, 'lpa_code' => 'LPA:1$smdp.test$CODE']]));
        self::runExample('order-sync.php', ['esimba' => Esimba::fake($sync), 'argv' => ['order-sync.php', '42', '2048']]);
        self::assertSame([42, 2048], [$body($sync, 0)['bundle_id'] ?? null, $body($sync, 0)['refill_mb'] ?? null]);

        $async = (new FakeTransport())->push(
            FakeTransport::json(['ack' => 'success', 'request_id' => self::REQUEST_ID]),
            FakeTransport::json(['ack' => 'success', 'status' => 'completed', 'result' => ['sim_cards' => [['iccid' => self::ICCID]]]]),
        );
        self::runExample('order-async-and-wait.php', ['esimba' => Esimba::fake($async), 'argv' => ['order-async-and-wait.php', '372', '3']]);
        self::assertSame([372, 3], [$body($async, 0)['bundle_id'] ?? null, $body($async, 0)['refill_days'] ?? null]);

        $refill = (new FakeTransport())->push(
            FakeTransport::json(['ack' => 'success', 'refills' => [['amount_mb' => 2048]]]),
            FakeTransport::json(['ack' => 'success']),
        );
        self::runExample('refill.php', ['esimba' => Esimba::fake($refill), 'argv' => ['refill.php', self::ICCID, '2048']]);
        self::assertSame(2048, $body($refill, 1)['amount_mb'] ?? null);
    }

    public function testOrderSync(): void
    {
        $transport = (new FakeTransport())->push(FakeTransport::json(['ack' => 'success', 'sim_card' => ['iccid' => self::ICCID, 'lpa_code' => 'LPA:1$smdp.test$CODE']]));

        $output = self::runExample('order-sync.php', ['esimba' => Esimba::fake($transport), 'bundleId' => 42, 'megabytes' => 1024, 'key' => self::KEY]);

        self::assertStringContainsString('ICCID: ' . self::ICCID, $output);
        self::assertStringContainsString('Install code: LPA:1$smdp.test$CODE', $output);
        self::assertSame(self::KEY, $transport->requests()[0]->headers['Idempotency-Key'] ?? null);
    }

    public function testOrderSyncTellsAnOrderNotPlacedFromAnUnknownOutcome(): void
    {
        $transport = (new FakeTransport())->push(
            FakeTransport::json(['ack' => 'fail', 'error_info' => ['code' => 'validation_failed', 'message' => 'Wrong bundle']], 422),
            TransportException::noAnswer('timed out'),
        );
        $esimba = Esimba::fake($transport);
        $vars = ['esimba' => $esimba, 'bundleId' => 42, 'megabytes' => 1024, 'key' => self::KEY];

        self::assertStringContainsString('Not ordered: ', self::runExample('order-sync.php', $vars));

        $unknown = self::runExample('order-sync.php', $vars);
        self::assertStringContainsString('Outcome unknown: ', $unknown);
        self::assertStringContainsString('Key of the call: ' . self::KEY, $unknown);

        self::assertStringContainsString('Wrong argument: ', self::runExample('order-sync.php', ['bundleId' => 0] + $vars));
    }

    public function testOrderAsyncAndWait(): void
    {
        $transport = (new FakeTransport())->push(
            FakeTransport::json(['ack' => 'success', 'request_id' => self::REQUEST_ID]),
            FakeTransport::json(['ack' => 'success', 'status' => 'processing']),
            FakeTransport::json(['ack' => 'success', 'status' => 'completed', 'result' => ['sim_cards' => [['iccid' => self::ICCID]]]]),
        );

        $output = self::runExample('order-async-and-wait.php', ['esimba' => Esimba::fake($transport), 'bundleId' => 77, 'days' => 7]);

        self::assertStringContainsString('Order request: ' . self::REQUEST_ID, $output);
        self::assertStringContainsString('ICCID: ' . self::ICCID, $output);
    }

    public function testOrderAsyncThatTheServerGaveUp(): void
    {
        $transport = (new FakeTransport())->push(
            FakeTransport::json(['ack' => 'success', 'request_id' => self::REQUEST_ID]),
            FakeTransport::json(['ack' => 'success', 'request_id' => self::REQUEST_ID, 'status' => 'failed', 'result' => ['ack' => 'fail', 'reason' => 'The order could not be completed.', 'code' => 'order_failed']]),
        );

        $output = self::runExample('order-async-and-wait.php', ['esimba' => Esimba::fake($transport), 'bundleId' => 77, 'days' => 7]);

        self::assertStringContainsString("The order failed: The order could not be completed.\nQuote this id to support: " . self::REQUEST_ID, $output);
        self::assertStringNotContainsString('ICCID', $output);
        // The order is not placed a second time, and the server is not asked again.
        self::assertCount(2, $transport->requests());
    }

    public function testOrderAsyncTellsAnOrderNotPlacedFromAnUnknownOutcome(): void
    {
        $run = static fn (Response $answer): string => self::runExample(
            'order-async-and-wait.php',
            ['esimba' => Esimba::fake((new FakeTransport())->push($answer)), 'bundleId' => 77, 'days' => 7],
        );

        // Refused by the check of the form, before anything was done.
        $notPlaced = $run(FakeTransport::json(['ack' => 'fail', 'error_info' => ['code' => 'validation_failed', 'message' => 'Wrong bundle']], 422));
        self::assertStringContainsString('Not ordered: ', $notPlaced);
        self::assertStringNotContainsString('Key of the call', $notPlaced);

        foreach ([
            // This refusal can come after the account was charged, so the example does not call it "not ordered".
            FakeTransport::json(['ack' => 'fail', 'error_info' => ['code' => 'sync_order_required', 'message' => 'Order it synchronously']], 422),
            FakeTransport::json(['ack' => 'error', 'error_info' => ['code' => 'internal_error', 'message' => 'Failed']], 500),
        ] as $answer) {
            $unknown = $run($answer);

            self::assertMatchesRegularExpression('/Outcome unknown: .*\nKey of the call: [0-9a-f-]{36}\n/', $unknown);
            self::assertStringNotContainsString('Order request', $unknown);
        }
    }

    public function testRefill(): void
    {
        $transport = (new FakeTransport())->push(
            FakeTransport::json(['ack' => 'success', 'refills' => [['amount_mb' => 1024]]]),
            FakeTransport::json(['ack' => 'success'], 200, ['X-Request-Id' => 'req-2']),
        );

        $output = self::runExample('refill.php', ['esimba' => Esimba::fake($transport), 'iccid' => self::ICCID, 'megabytes' => 1024]);

        self::assertStringContainsString('Available refills: ', $output);
        self::assertStringContainsString('Refilled. Request id: req-2', $output);
        self::assertSame('POST', $transport->requests()[1]->method);
    }

    public function testRefillOfALineThatIsNotThere(): void
    {
        $transport = (new FakeTransport())->push(FakeTransport::json(['ack' => 'fail', 'error_info' => ['code' => 'line_not_found', 'message' => 'No line']], 400));

        self::assertStringContainsString('No such line on this account', self::runExample('refill.php', ['esimba' => Esimba::fake($transport), 'iccid' => self::ICCID, 'megabytes' => 1024]));
    }

    public function testRefillRefusedAsBlockedIsNotToldAsNotRefilled(): void
    {
        $transport = (new FakeTransport())->push(
            FakeTransport::json(['ack' => 'success', 'refills' => []]),
            FakeTransport::json(['ack' => 'fail', 'error_info' => ['code' => 'line_blocked', 'message' => 'The line is blocked']], 400),
        );

        $output = self::runExample('refill.php', ['esimba' => Esimba::fake($transport), 'iccid' => self::ICCID, 'megabytes' => 1024]);

        self::assertStringContainsString('Outcome unknown, look at the line first', $output);
        self::assertStringContainsString('Key of the call: ', $output);
        self::assertStringNotContainsString('Not refilled', $output);
    }

    public function testRefillRefusedBeforeAnythingWasDone(): void
    {
        $transport = (new FakeTransport())->push(
            FakeTransport::json(['ack' => 'success', 'refills' => []]),
            FakeTransport::json(['ack' => 'fail', 'error_info' => ['code' => 'validation_failed', 'message' => 'Wrong amount']], 422),
        );

        self::assertStringContainsString('Not refilled: ', self::runExample('refill.php', ['esimba' => Esimba::fake($transport), 'iccid' => self::ICCID, 'megabytes' => 1024]));
    }

    public function testRefund(): void
    {
        $transport = (new FakeTransport())->push(FakeTransport::json(['ack' => 'success', 'refund_id' => 'rf-1', 'status' => 'pending']));

        $output = self::runExample('refund.php', ['esimba' => Esimba::fake($transport), 'reason' => 'Ordered by mistake', 'iccids' => [self::ICCID]]);

        self::assertStringContainsString('Refund request: rf-1, status: pending', $output);
    }

    public function testWebhookReceiver(): void
    {
        $key = 'webhook-key';
        $body = json_encode(['id' => 'evt-1', 'event' => 'simcard.usage.low_data', 'timestamp' => gmdate('c'), 'data' => ['iccid' => self::ICCID]], JSON_THROW_ON_ERROR);
        $signature = base64_encode(hash_hmac('sha256', $body, $key, true));
        $db = new \PDO('sqlite::memory:');

        self::assertStringContainsString('Low data on line ' . self::ICCID, self::runExample('webhook-receiver.php', ['rawBody' => $body, 'signature' => $signature, 'webhookKey' => $key, 'db' => $db]));
        self::assertSame("not accepted\n", self::runExample('webhook-receiver.php', ['rawBody' => $body, 'signature' => 'wrong', 'webhookKey' => $key, 'db' => $db]));
    }

    public function testWebhookReceiverActsOnAnEventOnce(): void
    {
        $key = 'webhook-key';
        $db = new \PDO('sqlite::memory:');
        $signed = static fn (string $body): array => ['rawBody' => $body, 'signature' => base64_encode(hash_hmac('sha256', $body, $key, true)), 'webhookKey' => $key, 'db' => $db];
        $event = ['event' => 'simcard.usage.low_data', 'timestamp' => gmdate('c'), 'data' => ['iccid' => self::ICCID]];

        $withId = json_encode(['id' => 'evt-1'] + $event, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Low data on line ' . self::ICCID, self::runExample('webhook-receiver.php', $signed($withId)));
        self::assertSame("Already handled\n", self::runExample('webhook-receiver.php', $signed($withId)));

        // A server that sends no id: a repeat brings the same bytes, another event other bytes.
        $withoutId = json_encode($event, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Low data on line ' . self::ICCID, self::runExample('webhook-receiver.php', $signed($withoutId)));
        self::assertSame("Already handled\n", self::runExample('webhook-receiver.php', $signed($withoutId)));
        $another = json_encode(['data' => ['iccid' => '8910300000005219999']] + $event, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Low data on line 8910300000005219999', self::runExample('webhook-receiver.php', $signed($another)));
    }

    public function testWebhookReceiverWhoseCommitFailsAnswersNothingAndActsOnTheRepeat(): void
    {
        $key = 'webhook-key';
        $body = json_encode(['id' => 'evt-2', 'event' => 'simcard.usage.low_data', 'timestamp' => gmdate('c'), 'data' => ['iccid' => self::ICCID]], JSON_THROW_ON_ERROR);
        // A database that ends the transaction itself when the commit fails, as some do on a
        // serialization failure or a lost connection; only the first commit fails.
        $db = new class ('sqlite::memory:') extends \PDO {
            public bool $failNextCommit = true;

            public function commit(): bool
            {
                if (! $this->failNextCommit) {
                    return parent::commit();
                }
                $this->failNextCommit = false;
                parent::rollBack();

                throw new \PDOException('SQLSTATE[40001]: Serialization failure');
            }
        };
        $signed = ['rawBody' => $body, 'signature' => base64_encode(hash_hmac('sha256', $body, $key, true)), 'webhookKey' => $key, 'db' => $db];

        $log = (string) tempnam(sys_get_temp_dir(), 'esimba');
        ini_set('error_log', $log);
        http_response_code(200);
        try {
            $first = self::runExample('webhook-receiver.php', $signed);
        } finally {
            ini_restore('error_log');
            $logged = (string) file_get_contents($log);
            unlink($log);
        }

        self::assertSame('', $first, 'Nothing is answered before the commit');
        self::assertSame(500, http_response_code(), 'The server must hear that the event was not taken');
        self::assertStringContainsString('Serialization failure', $logged);
        // Neither the work nor the key was kept: the event is acted on when it comes again.
        http_response_code(200);
        self::assertStringContainsString('Low data on line ' . self::ICCID, self::runExample('webhook-receiver.php', $signed));
        self::assertSame(200, http_response_code());
    }

    public function testWebhookReceiverAnswers500WhenTheDatabaseRefusesTheKey(): void
    {
        $key = 'webhook-key';
        $body = json_encode(['id' => 'evt-3', 'event' => 'simcard.usage.low_data', 'timestamp' => gmdate('c'), 'data' => ['iccid' => self::ICCID]], JSON_THROW_ON_ERROR);
        // A database that is there but refuses the write: locked, read-only, out of space.
        $db = new class ('sqlite::memory:') extends \PDO {
            /** @param array<array-key, mixed> $options */
            public function prepare(string $query, array $options = []): \PDOStatement|false
            {
                if (str_starts_with($query, 'INSERT')) {
                    throw new \PDOException('SQLSTATE[HY000]: General error: 8 attempt to write a readonly database');
                }

                return parent::prepare($query, $options);
            }
        };
        $signed = ['rawBody' => $body, 'signature' => base64_encode(hash_hmac('sha256', $body, $key, true)), 'webhookKey' => $key, 'db' => $db];

        $log = (string) tempnam(sys_get_temp_dir(), 'esimba');
        ini_set('error_log', $log);
        http_response_code(200);
        try {
            $output = self::runExample('webhook-receiver.php', $signed);
        } finally {
            ini_restore('error_log');
            $logged = (string) file_get_contents($log);
            unlink($log);
        }

        self::assertSame('', $output);
        self::assertSame(500, http_response_code(), 'The server must hear that the event was not taken, also with display_errors on');
        self::assertStringContainsString('readonly database', $logged);
        self::assertFalse($db->inTransaction());
        http_response_code(200);
    }

    public function testWebhookReceiverAnswers500WhenTheConnectionIsLostInTheTransaction(): void
    {
        $key = 'webhook-key';
        $body = json_encode(['id' => 'evt-4', 'event' => 'simcard.usage.low_data', 'timestamp' => gmdate('c'), 'data' => ['iccid' => self::ICCID]], JSON_THROW_ON_ERROR);
        // A connection that is gone: the driver still holds a transaction open, and neither the commit
        // nor the rollback reaches the server.
        $db = new class ('sqlite::memory:') extends \PDO {
            public function commit(): bool
            {
                throw new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            }

            public function rollBack(): bool
            {
                throw new \PDOException('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
            }
        };
        $signed = ['rawBody' => $body, 'signature' => base64_encode(hash_hmac('sha256', $body, $key, true)), 'webhookKey' => $key, 'db' => $db];

        $log = (string) tempnam(sys_get_temp_dir(), 'esimba');
        ini_set('error_log', $log);
        http_response_code(200);
        try {
            $output = self::runExample('webhook-receiver.php', $signed);
        } finally {
            ini_restore('error_log');
            $logged = (string) file_get_contents($log);
            unlink($log);
        }

        self::assertSame('', $output);
        self::assertSame(500, http_response_code(), 'A rollback that fails as well must not take the 500 away');
        self::assertStringContainsString('server has gone away', $logged);
        http_response_code(200);
    }

    public function testAWrongArgumentIsALineOfTextAndNothingIsSent(): void
    {
        $transport = new FakeTransport();
        $esimba = Esimba::fake($transport);

        self::assertStringContainsString('Wrong argument: ', self::runExample('refund.php', ['esimba' => $esimba, 'reason' => '', 'iccids' => []]));
        self::assertStringContainsString('Wrong argument: ', self::runExample('order-async-and-wait.php', ['esimba' => $esimba, 'bundleId' => 0, 'days' => 7]));
        self::assertStringContainsString('Wrong argument: ', self::runExample('refill.php', ['esimba' => $esimba, 'iccid' => '', 'megabytes' => 1024]));
        self::assertSame([], $transport->requests());
    }

    public function testBalanceWithAnAnswerThatIsNotTheApis(): void
    {
        // A base URL that points at some other site: a page instead of JSON.
        $transport = (new FakeTransport())->push(new Response(200, ['Content-Type' => 'text/html'], '<html>Welcome</html>'));

        self::assertStringContainsString('Failed: ', self::runExample('balance.php', ['esimba' => Esimba::fake($transport)]));
    }

    /** @return iterable<string, array{string|list<string>}> */
    public static function webhookKeysThatCannotBeUsed(): iterable
    {
        // Which keys cannot be used is the rule of Webhooks, checked there: the example has one answer
        // for all of them. Here are the two ways a key reaches it: alone, as a setting never filled in
        // comes, and in a list, which must get to Webhooks as it was given.
        yield 'no key' => [''];
        yield 'a new key and an old one that is not set' => [['webhook-key', '']];
    }

    /** @param string|list<string> $webhookKey */
    #[DataProvider('webhookKeysThatCannotBeUsed')]
    public function testWebhookReceiverWithAKeyItCannotUseAcceptsNothing(string|array $webhookKey): void
    {
        $log = (string) tempnam(sys_get_temp_dir(), 'esimba');
        ini_set('error_log', $log);

        try {
            $output = self::runExample('webhook-receiver.php', ['rawBody' => '{}', 'signature' => 'any', 'webhookKey' => $webhookKey]);
        } finally {
            ini_restore('error_log');
            $logged = (string) file_get_contents($log);
            unlink($log);
        }

        self::assertSame('', $output);
        self::assertStringContainsString('ESIMBA_WEBHOOK_KEY cannot be used', $logged);
    }

    public function testTestingWithoutTheNetwork(): void
    {
        $output = self::runExample('testing-without-network.php', []);

        self::assertSame(
            "Balance: 12.5\nRefused with the code payment_failed\nNo answer: timed out\n"
            . "GET https://sdk.invalid/api/v2/account_balance\nPOST https://sdk.invalid/api/v2/line/" . self::ICCID . "/refill\nGET https://sdk.invalid/api/v2/account_balance\n",
            $output,
        );
    }

    #[DataProvider('readmeBlocks')]
    public function testEveryBlockOfPhpInTheReadmeParses(string $code): void
    {
        // Throws a ParseError, which fails the test, when the block is not PHP that parses.
        self::assertNotSame([], token_get_all("<?php\n" . $code, TOKEN_PARSE));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function readmeBlocks(): iterable
    {
        preg_match_all('/```php\n(.*?)```/s', (string) file_get_contents(self::root() . '/README.md'), $blocks);

        foreach ($blocks[1] as $number => $code) {
            yield 'block ' . ($number + 1) . ': ' . strtok(trim($code), "\n") => [$code];
        }
    }

    private static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * Runs an example the way a partner would, with the variables it otherwise takes from the
     * command line and the environment, and gives back what it printed.
     *
     * @param array<string, mixed> $variables
     */
    private static function runExample(string $example, array $variables): string
    {
        $path = self::root() . '/examples/' . $example;

        // Without an Esimba of the test's an example builds one from the environment, where the keys
        // of the live tests may be: a unit test must never send a real request, least of all one that charges.
        if (! ($variables['esimba'] ?? null) instanceof Esimba && str_contains((string) file_get_contents($path), "/bootstrap.php'")) {
            self::fail($example . ' would build the SDK from the environment and send real requests: give it Esimba::fake()');
        }

        $print = static function () use ($path, $variables): void {
            // EXTR_SKIP: a variable named "path" must not replace the file that is run.
            extract($variables, EXTR_SKIP);

            require $path;
        };

        ob_start();
        try {
            $print();
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    }
}
