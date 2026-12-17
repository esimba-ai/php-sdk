<?php

declare(strict_types=1);

namespace Esimba\Sdk\Http;

/**
 * Keeps the query string of a request out of the SDK's own error messages and log records: it
 * carries what was searched for (common_filter: a name, a part of an ICCID), and a message ends up
 * in places the request itself never would. The path stays, the ICCID of a line's call in it
 * included: it names the call. The cause of a failure, kept as its previous exception
 * (TransportCause), has its words cut the same way.
 *
 * @internal
 */
final class QueryStrings
{
    /** What stands for words the rule failed on (a limit of the regex engine): they are not shown as they were. */
    private const string UNREADABLE = '(words withheld: the query string could not be cut from them)';

    private function __construct()
    {
    }

    /** The address of a request without its query string. */
    public static function cutFromUrl(string $url): string
    {
        $mark = strpos($url, '?');

        return $mark === false ? $url : substr($url, 0, $mark);
    }

    /**
     * Words that are not the SDK's own (a client's or a transport's error text) with the query
     * string cut from the addresses they quote, written the way the SDK builds them: a "?" right
     * after a character of an address and with a "=" further on, up to the next space, quote or
     * bracket. A question mark in a sentence stays. The text is not searched for keys.
     */
    public static function cutFromText(string $text): string
    {
        // (*SKIP): a stretch searched for "=" and found without one is not searched again from its
        // next "?", so a long text full of question marks takes time in step with its length.
        return preg_replace('~(?<=[\w/%.\~\-])\?[^\s"\'`<>)\]=]*+(?:=[^\s"\'`<>)\]]*+|(*SKIP)(*FAIL))~', '', $text) ?? self::UNREADABLE;
    }
}
