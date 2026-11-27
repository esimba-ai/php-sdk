<?php

declare(strict_types=1);

namespace Esimba\Sdk\Http;

/**
 * One HTTP request as the SDK hands it to a transport. The keys it carries are masked in
 * var_dump and print_r output; a transport reads the real values from $headers.
 */
final readonly class Request
{
    /**
     * @param array<string, string> $headers name => value
     */
    public function __construct(
        public string $method,
        public string $url,
        public array $headers = [],
        public ?string $body = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        $headers = $this->headers;
        foreach (array_keys($headers) as $name) {
            if (in_array(strtolower((string) $name), ['apikey', 'accesstoken'], true)) {
                $headers[$name] = '***';
            }
        }

        return ['method' => $this->method, 'url' => $this->url, 'headers' => $headers, 'body' => $this->body];
    }

    /** Header by name, case-insensitive. */
    public function header(string $name): ?string
    {
        foreach ($this->headers as $key => $value) {
            // PHP turns a numeric name ("123") into an integer key.
            if (strcasecmp((string) $key, $name) === 0) {
                return $value;
            }
        }

        return null;
    }
}
