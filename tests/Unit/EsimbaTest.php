<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Config;
use Esimba\Sdk\Exception\ConfigException;
use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Exception\EsimbaThrowable;
use Esimba\Sdk\Exception\ServerException;
use Esimba\Sdk\Http\Response;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\LineOrder;
use Esimba\Sdk\RequestOptions;
use Esimba\Sdk\Response\ApiResponse;
use Esimba\Sdk\Testing\FakeTransport;
use Esimba\Sdk\Testing\NoAnswerQueuedException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class EsimbaTest extends TestCase
{
    public function testFakeDoesNotRepeatRequests(): void
    {
        $transport = (new FakeTransport())->push(new Response(500));

        try {
            Esimba::fake($transport)->account()->balance();
            self::fail('Expected a ServerException');
        } catch (ServerException) {
            self::assertCount(1, $transport->requests());
        }
    }

    public function testFakeWithoutAnAnswerIsAMistakeInTheTestAndSaysWhichRequestHadNone(): void
    {
        foreach ([
            'GET https://sdk.invalid/api/v2/account_balance' => static fn (Esimba $esimba): mixed => $esimba->account()->balance(),
            'POST https://sdk.invalid/api/v2/line/create'    => static fn (Esimba $esimba): mixed => $esimba->orders()->create(LineOrder::forBundle(42, 1024)),
        ] as $request => $call) {
            try {
                $call(Esimba::fake(new FakeTransport()));
                self::fail('Expected a NoAnswerQueuedException');
            } catch (NoAnswerQueuedException $e) {
                self::assertStringContainsString($request, $e->getMessage());
                self::assertContains(\LogicException::class, class_parents($e));
                // A catch written for what the SDK throws, of either kind, must not swallow it: the test
                // that forgot an answer would pass by the branch that handles a failed order.
                self::assertNotContains(EsimbaException::class, class_parents($e));
                self::assertNotContains(EsimbaThrowable::class, class_implements($e));
            }
        }
    }

    public function testLoggerGivenToTheFacadeHearsAboutRequests(): void
    {
        $logger = new class () extends AbstractLogger {
            public int $records = 0;

            /**
             * @param mixed[] $context
             */
            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->records++;
            }
        };
        $transport = (new FakeTransport())->push(FakeTransport::json(['account_balance' => 1]));

        (new Esimba(new Config('https://a.test/api/v2', 'k', 't', retries: 0), $transport, $logger))->account()->balance();

        self::assertSame(1, $logger->records);
        self::assertSame('https://a.test/api/v2/account_balance', $transport->requests()[0]->url);
    }

    public function testAMistakeInTheCallingCodeIsNotAFailedCall(): void
    {
        $mistakes = [
            InvalidArgumentException::class => static fn (): mixed => Esimba::fake(new FakeTransport())->lines()->get('../lines'),
            ConfigException::class          => static fn (): mixed => new Config('not a url', 'k', 't'),
        ];

        foreach ($mistakes as $class => $mistake) {
            try {
                $mistake();
                self::fail('Expected a ' . $class);
            } catch (EsimbaThrowable $e) {
                self::assertInstanceOf($class, $e);
                self::assertInstanceOf(\InvalidArgumentException::class, $e);
                // A catch written for calls that fail must not swallow it.
                self::assertNotContains(EsimbaException::class, class_parents($e));
            }
        }
    }

    public function testResponseReadsLikeAnArrayAndCannotBeChanged(): void
    {
        $response = new ApiResponse(['data' => ['items' => [1, 2]], 'total' => 2, 'nothing' => null], 200, ['x-request-id' => 'r']);

        $data = $response['data'];
        self::assertIsArray($data);
        self::assertSame([1, 2], $data['items'] ?? null);
        self::assertTrue(isset($response['total']));
        self::assertFalse(isset($response['nothing']));
        self::assertFalse(isset($response['missing']));
        // A field that is there with null in it is read without a warning, and so is one asked about with ??.
        self::assertNull($response['nothing']);
        self::assertSame('none', $response['missing'] ?? 'none');
        self::assertSame(['data', 'total', 'nothing'], array_keys($response->toArray()));
        self::assertSame('{"data":{"items":[1,2]},"total":2,"nothing":null}', json_encode($response));
        self::assertSame('r', $response->requestId());
        self::assertSame('r', $response->header('X-Request-ID'));

        $this->expectException(\LogicException::class);
        $response['total'] = 3;
    }

    public function testAFieldThatIsNotInTheAnswerReadsAsNullWithAWarning(): void
    {
        $response = new ApiResponse(['sim_card' => ['iccid' => '8910300000005211234'], 'deactivation_date' => null]);

        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = [$level, $message];

            return true;
        });
        try {
            // A field the server sent with null in it is there: no warning.
            $there = $response['deactivation_date'];
            $warningsForAFieldThatIsThere = $warnings;
            // A misspelt name. Without the warning it reads as an empty value that looks like data.
            $value = $response['sim_cart'];
        } finally {
            restore_error_handler();
        }

        self::assertNull($there);
        self::assertCount(0, $warningsForAFieldThatIsThere);
        self::assertNull($value);
        self::assertCount(1, $warnings);
        self::assertSame(E_USER_WARNING, $warnings[0][0]);
        // The warning names the line that read the field: PHP itself would point into the SDK.
        self::assertStringStartsWith('Undefined field "sim_cart" in the API response, read in ' . __FILE__ . ' on line ', $warnings[0][1]);
    }

    public function testOneKeyIsHeldToOneCallAcrossTheServicesOfOneObject(): void
    {
        $options = new RequestOptions(idempotencyKey: '5f0c2b0e-1d1c-4f6e-9a57-0d2f5a3f8b11');
        $transport = (new FakeTransport())->push(FakeTransport::json(['ack' => 'success']));
        $esimba = Esimba::fake($transport);

        $esimba->lines()->refill('8910300000005211234', 1024, options: $options);

        try {
            $esimba->orders()->create(LineOrder::forBundle(5, refillMb: 1024), $options);
            self::fail('Expected an InvalidArgumentException');
        } catch (InvalidArgumentException) {
            self::assertCount(1, $transport->requests());
        }
    }
}
