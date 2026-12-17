<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\ErrorCode;
use Esimba\Sdk\Exception\ApiException;
use Esimba\Sdk\Exception\AuthenticationException;
use Esimba\Sdk\Exception\BundleUnavailableException;
use Esimba\Sdk\Exception\IdempotencyException;
use Esimba\Sdk\Exception\InvalidRequestException;
use Esimba\Sdk\Exception\LineStateException;
use Esimba\Sdk\Exception\NotFoundException;
use Esimba\Sdk\Exception\PermissionException;
use Esimba\Sdk\Exception\RateLimitException;
use Esimba\Sdk\Exception\ServerException;
use Esimba\Sdk\Http\ErrorParser;
use Esimba\Sdk\Http\Response;
use Esimba\Sdk\Testing\FakeTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ErrorParserTest extends TestCase
{
    private function parse(Response $response): ?ApiException
    {
        return (new ErrorParser())->toException($response, $response->body === '' ? [] : json_decode($response->body, true, 512, JSON_BIGINT_AS_STRING));
    }

    public function testEveryKnownCodeHasAClass(): void
    {
        // order_failed is no refusal of a request: it comes inside the result of an answer with HTTP 200,
        // and OrdersService::waitUntilCompleted() is what turns it into an OrderFailedException.
        $refusals = array_values(array_diff(ErrorCode::all(), [ErrorCode::ORDER_FAILED]));

        self::assertSame([], array_values(array_diff($refusals, array_keys(ErrorParser::CLASS_BY_CODE))), 'Codes without an exception class');
        self::assertSame([], array_values(array_diff(array_keys(ErrorParser::CLASS_BY_CODE), $refusals)), 'Classes for codes that do not exist');
    }

    public function testSuccessIsNotARefusal(): void
    {
        self::assertNull($this->parse(FakeTransport::json(['ack' => 'success', 'data' => ['code' => 'PROMO']])));
        self::assertNull($this->parse(FakeTransport::json([['id' => 1], ['id' => 2]])));
        self::assertNull($this->parse(new Response(204)));
        // A successful answer may hold a field called "code": only the refusal shape makes it one.
        self::assertNull($this->parse(FakeTransport::json(['ack' => 'success', 'code' => 'line_not_found'])));
    }

    public function testErrorInfoIsReadFirst(): void
    {
        $response = FakeTransport::json([
            'ack'        => 'fail',
            'reason'     => 'Old text',
            'code'       => 'bad_request',
            'error_info' => [
                'code'       => 'line_not_found',
                'message'    => 'Line was not found',
                'request_id' => 'req-body',
                'details'    => ['iccid' => ['unknown']],
            ],
        ], 404, ['X-Request-Id' => 'req-header']);

        $e = $this->parse($response);

        self::assertInstanceOf(NotFoundException::class, $e);
        self::assertSame('line_not_found', $e->errorCode());
        self::assertSame('Line was not found', $e->getMessage());
        self::assertSame('req-body', $e->requestId());
        self::assertSame(['iccid' => ['unknown']], $e->details());
        self::assertSame(404, $e->httpStatus());
        self::assertSame($response->body, $e->rawBody());
    }

    public function testRefusalWithHttp200IsStillARefusal(): void
    {
        $e = $this->parse(FakeTransport::json([
            'ack'        => 'fail',
            'reason'     => 'Bundle is out of stock',
            'code'       => 'bundle_out_of_stock',
            'error_info' => ['code' => 'bundle_out_of_stock', 'message' => 'Bundle is out of stock', 'request_id' => 'r1', 'details' => []],
        ]));

        self::assertInstanceOf(BundleUnavailableException::class, $e);
        self::assertSame(200, $e->httpStatus());
        self::assertSame([], $e->details());
    }

    public function testARefusalIsGroupedByWhatTheCallerCanDoAboutIt(): void
    {
        // The call has to change, the bundle stays on sale.
        foreach ([ErrorCode::ASYNC_ORDER_REQUIRED, ErrorCode::SYNC_ORDER_REQUIRED, ErrorCode::ORDER_LIMIT_EXCEEDED, ErrorCode::METHOD_NOT_ALLOWED] as $code) {
            self::assertSame(InvalidRequestException::class, ErrorParser::CLASS_BY_CODE[$code], $code);
        }
        // A repeat that does not match the first, not a refusal about money.
        self::assertSame(IdempotencyException::class, ErrorParser::CLASS_BY_CODE[ErrorCode::ORDER_ID_REUSED]);
    }

    public function testRootCodeIsUsedWhenThereIsNoErrorInfo(): void
    {
        $e = $this->parse(FakeTransport::json(['ack' => 'fail', 'reason' => 'Line is blocked', 'code' => 'line_blocked'], 400, ['X-Request-Id' => 'req-h']));

        self::assertInstanceOf(LineStateException::class, $e);
        self::assertSame('line_blocked', $e->errorCode());
        self::assertSame('Line is blocked', $e->getMessage());
        self::assertSame('req-h', $e->requestId());
    }

    public function testUnknownCodeComesAsTheBaseClassWithTheCodeKept(): void
    {
        $e = $this->parse(FakeTransport::json(['error_info' => ['code' => 'brand_new_reason', 'message' => 'New']], 404));

        self::assertNotNull($e);
        self::assertSame(ApiException::class, $e::class);
        self::assertSame('brand_new_reason', $e->errorCode());
    }

    /**
     * Servers that send no code yet: the class follows the HTTP status, the text is found in every older shape.
     *
     * @param array<string, mixed>     $body
     * @param class-string<\Throwable> $class
     */
    #[DataProvider('olderShapes')]
    public function testOlderShapesWithoutACode(int $status, array $body, string $class, string $message): void
    {
        $e = $this->parse(FakeTransport::json($body, $status));

        self::assertNotNull($e);
        self::assertSame($class, $e::class);
        self::assertNull($e->errorCode());
        self::assertSame($message, $e->getMessage());
    }

    /**
     * @return iterable<string, array{int, array<string, mixed>, class-string<\Throwable>, string}>
     */
    public static function olderShapes(): iterable
    {
        yield 'ack + reason' => [400, ['ack' => 'fail', 'reason' => 'something went wrong'], InvalidRequestException::class, 'something went wrong'];
        yield 'ack + message' => [403, ['ack' => 'error', 'message' => 'Not allowed'], PermissionException::class, 'Not allowed'];
        yield 'ack + error' => [404, ['ack' => 'fail', 'error' => 'Bundle not found'], NotFoundException::class, 'Bundle not found'];
        yield 'message' => [429, ['message' => 'Too Many Attempts.'], RateLimitException::class, 'Too Many Attempts.'];
        yield 'detail' => [401, ['detail' => 'Authentication credentials were not provided.'], AuthenticationException::class, 'Authentication credentials were not provided.'];
        yield 'status + error' => [200, ['status' => 'Request rejected', 'error' => 'Refund is not possible'], ApiException::class, 'Refund is not possible'];
        yield 'ack fail, HTTP 200' => [200, ['ack' => 'fail', 'reason' => 'No refills'], ApiException::class, 'No refills'];
        yield 'errors only' => [422, ['errors' => ['count' => ['must be a number']]], InvalidRequestException::class, 'The request did not pass validation'];
        yield 'server error' => [503, ['message' => 'Service Unavailable'], ServerException::class, 'Service Unavailable'];
        yield 'conflict' => [409, ['message' => 'Conflict'], ApiException::class, 'Conflict'];
    }

    public function testValidationErrorsBecomeDetails(): void
    {
        $e = $this->parse(FakeTransport::json(['message' => 'The given data was invalid.', 'errors' => ['count' => ['must be a number']], 'code' => 'validation_failed'], 422));

        self::assertInstanceOf(InvalidRequestException::class, $e);
        self::assertSame(['count' => ['must be a number']], $e->details());
    }

    public function testHtmlErrorPageIsReadByItsStatus(): void
    {
        $response = new Response(429, ['Retry-After' => '30', 'X-Request-Id' => 'req-html'], '<html><body>Too Many Requests</body></html>');

        $e = $this->parse($response);

        self::assertInstanceOf(RateLimitException::class, $e);
        self::assertSame('The API refused the request (HTTP 429)', $e->getMessage());
        self::assertSame(30.0, $e->retryAfter());
        self::assertSame('req-html', $e->requestId());
        self::assertSame($response->body, $e->rawBody());
    }

    public function testRedirectIsARefusalThatPointsAtBaseUrl(): void
    {
        foreach ([new Response(302, ['Location' => 'https://www.a.test/api/v2/account_balance']), new Response(301, ['Location' => 'https://www.a.test/'], '<html>Moved</html>')] as $response) {
            $e = $this->parse($response);

            self::assertNotNull($e);
            self::assertSame(ApiException::class, $e::class);
            self::assertNull($e->errorCode());
            self::assertStringContainsString('redirect (HTTP ' . $response->status . ')', $e->getMessage());
            self::assertStringContainsString('https://www.a.test/', $e->getMessage());
            self::assertStringContainsString('check base_url', $e->getMessage());
        }
    }

    public function testEmptyCodeInErrorInfoDoesNotMakeASuccessARefusal(): void
    {
        self::assertNull($this->parse(FakeTransport::json(['ack' => 'success', 'error_info' => ['code' => '']])));
    }

    public function testOddFieldTypesDoNotBreakParsing(): void
    {
        $e = $this->parse(FakeTransport::json(['ack' => 'fail', 'reason' => ['nested'], 'message' => 12, 'code' => ['x'], 'error_info' => 'text', 'errors' => 'no'], 400));

        self::assertInstanceOf(InvalidRequestException::class, $e);
        self::assertNull($e->errorCode());
        self::assertSame('The API refused the request (HTTP 400)', $e->getMessage());
        self::assertSame([], $e->details());
    }

    public function testUnknownCodeOfAServerFailureIsAServerException(): void
    {
        $failure = $this->parse(FakeTransport::json(['ack' => 'fail', 'message' => 'x', 'code' => 'provider_down'], 503));
        self::assertInstanceOf(ServerException::class, $failure);
        self::assertSame('provider_down', $failure->errorCode());

        $refusal = $this->parse(FakeTransport::json(['ack' => 'fail', 'message' => 'x', 'code' => 'brand_new_rule'], 422));
        self::assertNotNull($refusal);
        self::assertSame(ApiException::class, $refusal::class);
    }
}
