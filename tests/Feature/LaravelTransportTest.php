<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Http\LaravelTransport;
use CloudCatch\StatamicTranslator\Http\Response;
use CloudCatch\StatamicTranslator\Http\TransportError;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

final class LaravelTransportTest extends TestCase
{
    public function test_it_sends_every_request_and_keeps_the_order(): void
    {
        Http::fake([
            'https://api.test/one' => Http::response('{"n":1}', 200, ['Retry-After' => '3']),
            'https://api.test/two' => Http::response('{"n":2}', 429),
        ]);

        $out = (new LaravelTransport)->postMany([
            ['url' => 'https://api.test/one', 'args' => ['body' => '{}', 'headers' => ['Authorization' => 'x'], 'timeout' => 3]],
            ['url' => 'https://api.test/two', 'args' => ['body' => '{}']],
        ]);

        $this->assertCount(2, $out);
        $this->assertInstanceOf(Response::class, $out[0]);
        $this->assertSame(200, $out[0]->status);
        $this->assertSame('{"n":1}', $out[0]->body);
        $this->assertSame('3', $out[0]->header('retry-after'));
        $this->assertSame(429, $out[1]->status);
    }

    public function test_a_failed_connection_is_reported_in_its_slot(): void
    {
        Http::fake([
            'https://api.test/ok' => Http::response('{}', 200),
            'https://api.test/bad' => fn () => throw new ConnectionException('timed out'),
        ]);

        $out = (new LaravelTransport)->postMany([
            ['url' => 'https://api.test/ok', 'args' => []],
            ['url' => 'https://api.test/bad', 'args' => []],
        ]);

        $this->assertInstanceOf(Response::class, $out[0]);
        $this->assertInstanceOf(TransportError::class, $out[1]);
    }

    public function test_no_requests_means_no_work(): void
    {
        $this->assertSame([], (new LaravelTransport)->postMany([]));
    }
}
