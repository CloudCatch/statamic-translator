<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Support;

use CloudCatch\StatamicTranslator\Providers\WpHttpTransport;
use WpOrg\Requests\Exception as Requests_Exception;
use WpOrg\Requests\Response;

/**
 * The real transport with the Requests library swapped out.
 *
 * Everything around the library call — argument mapping, grouping, response
 * conversion, ordering — is production code and runs for real here. Only the
 * network is replaced, so these tests guard the parts that can actually break.
 */
final class FakeMultiTransport extends WpHttpTransport
{
    /**
     * Prepared groups handed to the library, one entry per group.
     *
     * @var array<int, array<int, array<string, mixed>>>
     */
    public array $groups = [];

    /**
     * Outcomes to return, consumed in order across all groups.
     *
     * @var array<int, Response|Requests_Exception>
     */
    private array $outcomes = [];

    /**
     * Thrown instead of dispatching, if set.
     */
    private ?Requests_Exception $fatal = null;

    /**
     * Queue a successful response.
     *
     * @param  int  $status  Status code.
     * @param  string  $body  Response body.
     */
    public function queue_response(int $status, string $body): void
    {
        $response = new Response;
        $response->status_code = $status;
        $response->body = $body;
        $response->success = $status >= 200 && $status < 300;
        $response->url = 'https://api.deepl.com/v2/translate';

        $this->outcomes[] = $response;
    }

    /**
     * Queue a per-request failure.
     *
     * @param  string  $message  Failure description.
     */
    public function queue_failure(string $message): void
    {
        $this->outcomes[] = new Requests_Exception($message, 'curlerror');
    }

    /**
     * Make the whole dispatch throw.
     *
     * @param  string  $message  Failure description.
     */
    public function fail_entirely(string $message): void
    {
        $this->fatal = new Requests_Exception($message, 'curlerror');
    }

    /**
     * {@inheritDoc}
     *
     * @param  array<int, array<string, mixed>>  $prepared  Requests-shaped request specs.
     * @return array<int, Response|Requests_Exception>
     *
     * @throws Requests_Exception If the group was set to fail outright.
     */
    protected function dispatch(array $prepared): array
    {
        $this->groups[] = $prepared;

        if ($this->fatal !== null) {
            throw $this->fatal;
        }

        $results = [];

        foreach (array_keys($prepared) as $key) {
            $results[$key] = array_shift($this->outcomes) ?? new Requests_Exception('no outcome queued', 'test');
        }

        return $results;
    }
}
