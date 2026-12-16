<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Support;

use CloudCatch\StatamicTranslator\Contracts\HttpTransport;
use CloudCatch\StatamicTranslator\Http\Response;
use CloudCatch\StatamicTranslator\Http\TransportError;

/**
 * HttpTransport that records dispatches instead of making them.
 *
 * The interesting property is how many times postMany() is called versus how many
 * requests each call carried: that is the difference between a page costing one
 * round trip and costing one per chunk.
 */
final class RecordingTransport implements HttpTransport
{
    /**
     * Requests seen, grouped by the postMany() call that carried them.
     *
     * @var array<int, array<int, array{url:string, args:array<string, mixed>}>>
     */
    public array $dispatches = [];

    /**
     * Canned responses, served in order across all calls.
     *
     * @var array<int, Response|TransportError>
     */
    private array $responses = [];

    /**
     * Queue a response to be served to the next request.
     *
     * @param  Response|TransportError  $response  Response or error.
     */
    public function queue($response): void
    {
        $this->responses[] = $response;
    }

    /**
     * Every request seen, flattened across dispatches.
     *
     * @return array<int, array{url:string, args:array<string, mixed>}>
     */
    public function requests(): array
    {
        return array_merge(...array_values($this->dispatches));
    }

    /**
     * {@inheritDoc}
     *
     * @param  array<int, array{url:string, args:array<string, mixed>}>  $requests  Requests to send.
     * @return array<int, Response|TransportError> Responses keyed like $requests.
     */
    public function postMany(array $requests): array
    {
        $this->dispatches[] = array_values($requests);

        $responses = [];

        foreach (array_keys($requests) as $key) {
            $responses[$key] = array_shift($this->responses) ?? new Response(200, '{}');
        }

        return $responses;
    }
}
