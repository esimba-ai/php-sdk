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
     * @param array<string, string> $headers name => value, any case
     */
    public function __construct(
        public int $status,
        array $headers = [],
        public string $body = '',
    ) {
        $normalized = [];
        foreach ($headers as $name => $value) {
            // PHP turns a numeric name ("123") into an integer key.
            $normalized[strtolower((string) $name)] = $value;
        }
        $this->headers = $normalized;
    }

    /** Header by name, case-insensitive. */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)] ?? null;
    }
}
