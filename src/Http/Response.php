<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Http;

/**
 * Immutable HTTP response as seen by providers.
 */
final class Response
{
    /**
     * @param array<string, string> $headers Lower-cased header name => value.
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = []
    ) {
    }

    public function header(string $name): string
    {
        return $this->headers[strtolower($name)] ?? '';
    }
}
