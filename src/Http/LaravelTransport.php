<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Http;

use CloudCatch\StatamicTranslator\Contracts\HttpTransport;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Pool;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Sends provider requests through Laravel's HTTP client, concurrently.
 *
 * A large page becomes several provider requests. Running them as one pool
 * turns page size into bytes on the wire instead of round trips.
 */
final class LaravelTransport implements HttpTransport
{
    /**
     * @param  array<int, array{url:string, args:array<string, mixed>}>  $requests
     * @return array<int, Response|TransportError>
     */
    public function postMany(array $requests): array
    {
        if ($requests === []) {
            return [];
        }

        $keys = array_keys($requests);

        try {
            $responses = Http::pool(function (Pool $pool) use ($requests, $keys) {
                $calls = [];

                foreach ($keys as $key) {
                    $request = $requests[$key];
                    $args = $request['args'] ?? [];

                    $calls[] = $pool->as((string) $key)
                        ->withHeaders($args['headers'] ?? [])
                        ->timeout((float) ($args['timeout'] ?? 15))
                        ->withBody((string) ($args['body'] ?? ''), $this->contentType($args['headers'] ?? []))
                        ->post($request['url']);
                }

                return $calls;
            });
        } catch (Throwable $e) {
            return array_fill_keys($keys, new TransportError($e->getMessage()));
        }

        $out = [];

        foreach ($keys as $key) {
            $response = $responses[(string) $key] ?? null;

            if ($response instanceof ConnectionException || $response instanceof Throwable) {
                $out[$key] = new TransportError($response->getMessage());

                continue;
            }

            if ($response === null) {
                $out[$key] = new TransportError('No response.');

                continue;
            }

            $headers = [];

            foreach ($response->headers() as $name => $values) {
                $headers[strtolower((string) $name)] = is_array($values) ? (string) ($values[0] ?? '') : (string) $values;
            }

            $out[$key] = new Response($response->status(), $response->body(), $headers);
        }

        return $out;
    }

    /**
     * @param  array<string, string>  $headers
     */
    private function contentType(array $headers): string
    {
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'content-type') {
                return (string) $value;
            }
        }

        return 'application/json';
    }
}
