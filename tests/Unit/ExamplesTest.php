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

    public function testOrderAsyncThatIsNotPlaced(): void
    {
        $transport = (new FakeTransport())->push(FakeTransport::json(['ack' => 'fail', 'error_info' => ['code' => 'sync_order_required', 'message' => 'Order it synchronously']], 422));

        $output = self::runExample('order-async-and-wait.php', ['esimba' => Esimba::fake($transport), 'bundleId' => 77, 'days' => 7]);

        // This refusal can come after the account was charged, so the example does not call it "not ordered".
        self::assertStringContainsString('Outcome unknown: ', $output);
        self::assertStringNotContainsString('Order request', $output);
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

        self::assertStringContainsString('Low data on line ' . self::ICCID, self::runExample('webhook-receiver.php', ['rawBody' => $body, 'signature' => $signature, 'webhookKey' => $key]));
        self::assertSame("not accepted\n", self::runExample('webhook-receiver.php', ['rawBody' => $body, 'signature' => 'wrong', 'webhookKey' => $key]));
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

    public function testOrderAsyncWithAnUnknownOutcomeShowsItsKey(): void
    {
        $transport = (new FakeTransport())->push(FakeTransport::json(['ack' => 'error', 'error_info' => ['code' => 'internal_error', 'message' => 'Failed']], 500));

        $output = self::runExample('order-async-and-wait.php', ['esimba' => Esimba::fake($transport), 'bundleId' => 77, 'days' => 7]);

        self::assertMatchesRegularExpression('/Outcome unknown: .*\nKey of the call: [0-9a-f-]{36}\n/', $output);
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
        yield 'no key' => [''];
        yield 'a key of spaces only' => [' '];
        yield 'a key with a character that cannot be seen' => ["\xEF\xBB\xBFwebhook-key"];
        yield 'an empty list' => [[]];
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
