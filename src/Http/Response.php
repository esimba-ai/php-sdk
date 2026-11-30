<?php

declare(strict_types=1);

namespace Esimba\Sdk\Http;

/**
 * One HTTP response as a transport hands it back, before the SDK reads anything into it.
 */
final readonly class Response
{
    /** @var array<string, string> lower-case name => value */
    public array $headers;

    /**
     * @param array<string, string|list<string>> $headers name => value, any case. A value that is a list, as
     *                                                    PSR-7 gives headers, is joined with ", "
     */
    public function __construct(
        public int $status,
        array $headers = [],
        public string $body = '',
    ) {
        $normalized = [];
        foreach ($headers as $name => $value) {
            // PHP turns a numeric name ("123") into an integer key.
            $normalized[strtolower((string) $name)] = self::headerValue($value);
        }
        $this->headers = $normalized;
    }

    /**
     * Whatever a transport hands over, header() answers with a string: a header of a shape that
     * was not expected must not break the reading of a refusal.
     */
    private static function headerValue(mixed $value): string
    {
        $parts = [];
        foreach (is_array($value) ? $value : [$value] as $part) {
            if (is_scalar($part) || $part instanceof \Stringable) {
                $parts[] = (string) $part;
            }
        }

        return implode(', ', $parts);
    }

    /** Header by name, case-insensitive. */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
