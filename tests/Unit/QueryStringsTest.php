<?php

declare(strict_types=1);

namespace Esimba\Sdk\Tests\Unit;

use Esimba\Sdk\Http\QueryStrings;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class QueryStringsTest extends TestCase
{
    #[DataProvider('texts')]
    public function testTheQueryStringIsCutFromWordsThatAreNotTheSdksOwn(string $text, string $expected): void
    {
        self::assertSame($expected, QueryStrings::cutFromText($text));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function texts(): iterable
    {
        $q = '?iccid=8910300000005211234&page=2';

        yield 'an address at the end' => ['timed out for https://a.test/api/v2/lines' . $q, 'timed out for https://a.test/api/v2/lines'];
        yield 'an address in quotes, a sentence after it' => ['for "https://a.test/x' . $q . '". Is the server down? Try later', 'for "https://a.test/x". Is the server down? Try later'];
        yield 'two addresses' => ['https://a.test/x?a=1 redirected to https://b.test/y?b=2', 'https://a.test/x redirected to https://b.test/y'];
        yield 'in brackets' => ['(see https://a.test/x' . $q . ') more', '(see https://a.test/x) more'];
        yield 'in backticks' => ['`GET https://a.test/x' . $q . '` resulted in a 500', '`GET https://a.test/x` resulted in a 500'];
        yield 'in angle and square brackets' => ['<https://a.test/x' . $q . '>, [https://a.test/y' . $q . '] next', '<https://a.test/x>, [https://a.test/y] next'];
        yield 'a path without a scheme' => ['GET /api/v2/lines' . $q . ' failed', 'GET /api/v2/lines failed'];
        yield 'a host without a scheme' => ['a.test/api/v2/lines' . $q, 'a.test/api/v2/lines'];
        // rawurlencode() leaves a tilde as it is, so a path the SDK builds may end with one.
        yield 'a tilde before the question mark' => ['GET /api/v2/x/abc~' . $q, 'GET /api/v2/x/abc~'];
        yield 'a query the way the SDK builds it' => [
            'for https://a.test/api/v2/transactions?page=1&per_page=25&common_filter=O%27Brien%20%2889%29&ids%5B0%5D=1&e= failed',
            'for https://a.test/api/v2/transactions failed',
        ];
        yield 'a scheme in capitals' => ['HTTPS://a.test/x' . $q, 'HTTPS://a.test/x'];
        yield 'questions in a sentence stay' => ['Is the server down? Why? what?now', 'Is the server down? Why? what?now'];
        yield 'a question that has an equals sign later stays' => ['Down? a = b', 'Down? a = b'];
        yield 'nothing to cut' => ['connection reset by peer', 'connection reset by peer'];
        yield 'an empty text' => ['', ''];
        yield 'bytes that are not UTF-8' => ["bad \xC3\x28 https://a.test/x" . $q, "bad \xC3\x28 https://a.test/x"];
    }

    public function testWordsTheRuleFailedOnAreNotShownAsTheyWere(): void
    {
        // The regex engine gives up when it is allowed no steps back at all; the text must not pass uncleaned.
        $limit = ini_set('pcre.backtrack_limit', '1');
        $jit = ini_set('pcre.jit', '0');
        try {
            $result = QueryStrings::cutFromText('for https://a.test/x?iccid=8910300000005211234');
        } finally {
            if ($limit !== false) {
                ini_set('pcre.backtrack_limit', $limit);
            }
            if ($jit !== false) {
                ini_set('pcre.jit', $jit);
            }
        }

        self::assertStringNotContainsString('8910300000005211234', $result);
        self::assertSame('(words withheld: the query string could not be cut from them)', $result);
    }

    public function testALongTextFullOfQuestionMarksDoesNotStallTheCall(): void
    {
        // The worst there is for the rule: every "?" could start a query string, and none does.
        $text = str_repeat('a?', 200_000) . ' =';

        $started = microtime(true);
        $result = QueryStrings::cutFromText($text);

        self::assertSame($text, $result);
        self::assertLessThan(1.0, microtime(true) - $started);
    }

    public function testTheAddressOfARequestIsNamedWithoutItsQueryString(): void
    {
        self::assertSame('https://a.test/api/v2/lines', QueryStrings::cutFromUrl('https://a.test/api/v2/lines?iccid=891&x=?'));
        self::assertSame('https://a.test/api/v2/lines', QueryStrings::cutFromUrl('https://a.test/api/v2/lines'));
    }
}
