<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Http\Request;
use Esimba\Sdk\Http\Response;
use PHPUnit\Framework\TestCase;

final class HttpMessageTest extends TestCase
{
    public function testAHeaderWithANumericNameDoesNotBreakAResponse(): void
    {
        // PHP stores the key "123" as the integer 123.
        /** @var array<string, string> $headers */
        $headers = ['123' => 'x', 'X-Request-Id' => 'req-1'];

        $response = new Response(200, $headers);

        self::assertSame('x', $response->header('123'));
        self::assertSame('req-1', $response->header('x-request-id'));
    }

    public function testAHeaderWithANumericNameDoesNotBreakARequest(): void
    {
        /** @var array<string, string> $headers */
        $headers = ['123' => 'x', 'apiKey' => 'secret'];

        $request = new Request('GET', 'https://a.test/', $headers);

        self::assertSame('x', $request->header('123'));
        self::assertSame('secret', $request->header('APIKEY'));
        self::assertStringNotContainsString('secret', print_r($request, true));
    }
}
