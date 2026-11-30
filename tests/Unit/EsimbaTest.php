<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Config;
use Esimba\Sdk\Exception\AuthenticationException;
use Esimba\Sdk\Exception\ConfigException;
use Esimba\Sdk\Exception\InvalidArgumentException;
use Esimba\Sdk\Exception\EsimbaException;
use Esimba\Sdk\Exception\EsimbaThrowable;
use Esimba\Sdk\Exception\ServerException;
use Esimba\Sdk\Http\Response;
use Esimba\Sdk\Esimba;
use Esimba\Sdk\Response\ApiResponse;
use Esimba\Sdk\Testing\FakeTransport;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class EsimbaTest extends TestCase
{
    public function testBalanceThroughTheFake(): void
    {
        $transport = (new FakeTransport())->push(FakeTransport::json(['ack' => 'success', 'balance' => 99.5, 'currency' => 'USD']));

        $balance = Esimba::fake($transport)->account()->balance();

        self::assertSame(99.5, $balance['balance']);
        self::assertSame('GET', $transport->requests()[0]->method);
        self::assertSame('https://sdk.invalid/api/v2/account_balance', $transport->requests()[0]->url);
    }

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

    public function testFakeWithoutAnAnswerSaysWhichRequestHadNone(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('GET https://sdk.invalid/api/v2/account_balance');

        Esimba::fake(new FakeTransport())->account()->balance();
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

    public function testEveryFailureCanBeCaughtAsEsimbaException(): void
    {
        $transport = (new FakeTransport())->push(FakeTransport::json(['detail' => 'Invalid keys', 'code' => 'unauthenticated'], 401));

        try {
            Esimba::fake($transport)->account()->balance();
            self::fail('Expected an exception');
        } catch (EsimbaException $e) {
            self::assertInstanceOf(AuthenticationException::class, $e);
            self::assertSame('Invalid keys', $e->getMessage());
        }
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
        self::assertNull($response['missing']);
        self::assertSame(['data', 'total', 'nothing'], array_keys($response->toArray()));
        self::assertSame('{"data":{"items":[1,2]},"total":2,"nothing":null}', json_encode($response));
        self::assertSame('r', $response->requestId());
        self::assertSame('r', $response->header('X-Request-ID'));

        $this->expectException(\LogicException::class);
        $response['total'] = 3;
    }
}
