<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Connectors\ConnectorCredentials;
use CloudCatch\StatamicTranslator\Dto\TranslationRequest;
use CloudCatch\StatamicTranslator\Http\Response;
use CloudCatch\StatamicTranslator\Http\TransportError;
use CloudCatch\StatamicTranslator\Providers\DeepLTranslationProvider;
use CloudCatch\StatamicTranslator\Providers\ProviderCircuit;
use CloudCatch\StatamicTranslator\Providers\ProviderError;
use CloudCatch\StatamicTranslator\Providers\TranslationBatcher;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Tests\Support\RecordingLogger;
use CloudCatch\StatamicTranslator\Tests\Support\RecordingTransport;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use Illuminate\Support\Carbon;

/**
 * How a page's requests reach the provider, and how long they are given.
 *
 * Providers cap strings per request, so a long page is several requests no matter
 * what. What matters for a visitor is whether those requests are paid for one
 * after another or all at once.
 *
 * @covers \CloudCatch\StatamicTranslator\Providers\HttpTranslationProvider
 * @covers \CloudCatch\StatamicTranslator\Providers\WpHttpTransport
 */
final class ProviderConcurrencyTest extends TestCase
{
    private const DEEPL_SETTING = 'connectors_translation_provider_deepl_api_key';

    private RecordingTransport $transport;

    protected function setUp(): void
    {
        parent::setUp();
        Hooks::flush();

        $this->transport = new RecordingTransport;

        $this->app['config']->set('translator.providers.deepl.api_key', 'deepl-secret-key');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        unset($_SERVER['HTTP_X_STATAMIC_TRANSLATOR_PRETRANSLATE']);
        (new ProviderCircuit)->close('deepl');

        parent::tearDown();
    }

    /**
     * A DeepL provider whose requests are recorded rather than sent.
     */
    private function provider(): DeepLTranslationProvider
    {
        return new DeepLTranslationProvider(
            new ConnectorCredentials,
            new TranslationBatcher,
            $this->transport,
            new RecordingLogger
        );
    }

    /**
     * Build a run of numbered segments.
     *
     * @param  int  $count  How many segments.
     * @return TranslationRequest[] Keyed by segment id.
     */
    private function segments(int $count): array
    {
        $segments = [];

        for ($i = 0; $i < $count; $i++) {
            $id = sprintf('hash-%03d', $i);
            $segments[$id] = new TranslationRequest($id, sprintf('Sentence %d', $i), '');
        }

        return $segments;
    }

    /**
     * Queue a DeepL-shaped success covering one chunk of the given size.
     *
     * @param  int  $offset  Index of the first segment in the chunk.
     * @param  int  $count  Segments in the chunk.
     */
    private function queueChunk(int $offset, int $count): void
    {
        $translations = [];

        for ($i = $offset; $i < $offset + $count; $i++) {
            $translations[] = ['text' => sprintf('Frase %d', $i)];
        }

        $this->transport->queue(
            new Response(200, (string) json_encode(['translations' => $translations]), [])
        );
    }

    public function test_a_page_needing_several_requests_sends_the_rest_together(): void
    {
        // The first chunk is a probe: a quota refusal must not also spend the
        // other two requests. Everything after that still goes out together.
        $this->queueChunk(0, 50);
        $this->queueChunk(50, 50);
        $this->queueChunk(100, 20);

        $result = $this->provider()->translateBatch($this->segments(120), 'en', 'es');

        $this->assertCount(2, $this->transport->dispatches);
        $this->assertCount(1, $this->transport->dispatches[0], 'The first chunk goes alone.');
        $this->assertCount(2, $this->transport->dispatches[1], 'The rest of the page goes together.');
        $this->assertSame(3, $result->request_count);
    }

    public function test_each_chunk_is_mapped_back_onto_its_own_segments(): void
    {
        $this->queueChunk(0, 50);
        $this->queueChunk(50, 50);
        $this->queueChunk(100, 20);

        $result = $this->provider()->translateBatch($this->segments(120), 'en', 'es');

        $this->assertCount(120, $result->results);
        $this->assertSame('Frase 0', $result->results['hash-000']->text);
        $this->assertSame('Frase 75', $result->results['hash-075']->text);
        $this->assertSame('Frase 119', $result->results['hash-119']->text);
        $this->assertSame([], $result->failed);
    }

    public function test_one_failed_request_does_not_cost_the_others(): void
    {
        $this->queueChunk(0, 50);
        $this->transport->queue(new TransportError('Operation timed out', 'http_request_failed'));
        $this->queueChunk(100, 20);

        $result = $this->provider()->translateBatch($this->segments(120), 'en', 'es');

        $this->assertCount(70, $result->results);
        $this->assertCount(50, $result->failed, 'Only the segments in the failed request may be reported failed.');
        $this->assertContains('hash-050', $result->failed);
        $this->assertArrayHasKey('hash-119', $result->results);
        $this->assertStringContainsString('Operation timed out', (string) $result->error);
    }

    /**
     * Queue a throttling refusal.
     *
     * @param  string  $retry_after  Value for the Retry-After header, if any.
     */
    private function queueThrottled(string $retry_after = ''): void
    {
        $this->transport->queue(
            new Response(429, '{"message":"Too many requests"}', $retry_after === '' ? [] : ['retry-after' => $retry_after])
        );
    }

    public function test_a_throttled_request_is_tried_once_more(): void
    {
        $this->queueChunk(0, 50);
        $this->queueThrottled();
        $this->queueChunk(100, 20);
        // The retry of the middle chunk.
        $this->queueChunk(50, 50);

        $result = $this->provider()->translateBatch($this->segments(120), 'en', 'es');

        $this->assertCount(3, $this->transport->dispatches, 'Probe, the rest of the page, then the retry.');
        $this->assertCount(1, $this->transport->dispatches[2], 'Only the throttled request may be sent again.');
        $this->assertCount(120, $result->results);
        $this->assertSame('Frase 75', $result->results['hash-075']->text);
        $this->assertSame([], $result->failed);
        $this->assertSame(4, $result->request_count, 'The retry counts as a request that was made.');
    }

    public function test_a_request_throttled_twice_gives_up_rather_than_looping(): void
    {
        $this->queueChunk(0, 50);
        $this->queueThrottled();
        $this->queueChunk(100, 20);
        $this->queueThrottled();

        $result = $this->provider()->translateBatch($this->segments(120), 'en', 'es');

        $this->assertCount(3, $this->transport->dispatches);
        $this->assertCount(70, $result->results);
        $this->assertCount(50, $result->failed);
        $this->assertStringContainsString('http_429', (string) $result->error);
    }

    public function test_an_unaffordable_retry_after_is_not_waited_out(): void
    {
        Hooks::addFilter('translator_max_retry_wait', static fn () => 0.0);

        $this->queueThrottled('120');
        $this->queueChunk(0, 1);

        $start = microtime(true);
        $result = $this->provider()->translateBatch($this->segments(1), 'en', 'es');

        $this->assertLessThan(1.0, microtime(true) - $start, 'A page cannot wait out a provider queue.');
        $this->assertCount(1, $result->results);
    }

    public function test_a_retry_after_http_date_is_parsed_and_actually_waited(): void
    {
        Hooks::addFilter('translator_max_retry_wait', static fn () => 5.0);

        // RFC 7231 permits an HTTP-date as well as delta-seconds. Casting it
        // straight to float, as before, silently reads it as 0 and skips the
        // wait entirely rather than parsing it.
        $this->queueThrottled(gmdate('D, d M Y H:i:s', time() + 1).' GMT');
        $this->queueChunk(0, 1);

        $start = microtime(true);
        $this->provider()->translateBatch($this->segments(1), 'en', 'es');
        $elapsed = microtime(true) - $start;

        $this->assertGreaterThanOrEqual(0.5, $elapsed, 'An HTTP-date Retry-After must be parsed into a real wait, not read as zero.');
        $this->assertLessThan(3.0, $elapsed);
    }

    public function test_a_visitor_is_never_made_to_wait_long(): void
    {
        $this->queueChunk(0, 1);

        $this->provider()->translateBatch($this->segments(1), 'en', 'es');

        $this->assertSame(3.0, $this->transport->requests()[0]['args']['timeout']);
    }

    public function test_the_timeout_remains_filterable(): void
    {
        Hooks::addFilter('translator_provider_timeout', static fn () => 1.5);
        $this->queueChunk(0, 1);

        $this->provider()->translateBatch($this->segments(1), 'en', 'es');

        $this->assertSame(1.5, $this->transport->requests()[0]['args']['timeout']);
    }

    /**
     * Build interchangeable POST requests.
     *
     * @param  int  $count  How many.
     * @return array<int, array{url:string, args:array<string, mixed>}>
     */
    private function plainRequests(int $count): array
    {
        $requests = [];

        for ($i = 0; $i < $count; $i++) {
            $requests[] = [
                'url' => 'https://api.deepl.com/v2/translate',
                'args' => [
                    'body' => '{"i":'.$i.'}',
                    'timeout' => 3.0,
                ],
            ];
        }

        return $requests;
    }

    /**
     * Queue DeepL's monthly-quota refusal.
     */
    private function queueQuota(): void
    {
        $this->transport->queue(
            new Response(456, '{"message":"Quota exceeded"}', [])
        );
    }

    public function test_a_quota_refusal_does_not_spend_the_rest_of_the_page(): void
    {
        $this->queueQuota();
        $this->queueChunk(50, 50);
        $this->queueChunk(100, 20);

        $result = $this->provider()->translateBatch($this->segments(120), 'en', 'es');

        $this->assertCount(1, $this->transport->dispatches);
        $this->assertCount(1, $this->transport->dispatches[0]);
        $this->assertSame(1, $result->request_count);
        $this->assertCount(120, $result->failed);
        $this->assertStringContainsString('http_456', (string) $result->error);
        $this->assertTrue((new ProviderCircuit)->isOpen('deepl'));
        $this->assertSame(ProviderError::QUOTA, (new ProviderCircuit)->reason('deepl'));
    }

    public function test_an_open_circuit_sends_nothing(): void
    {
        (new ProviderCircuit)->trip('deepl', ProviderError::QUOTA);

        $result = $this->provider()->translateBatch($this->segments(10), 'en', 'es');

        $this->assertSame([], $this->transport->dispatches);
        $this->assertSame(0, $result->request_count);
        $this->assertStringStartsWith('circuit_open:', (string) $result->error);
    }

    public function test_a_second_429_opens_the_short_circuit(): void
    {
        $this->queueThrottled();
        $this->queueThrottled();

        $result = $this->provider()->translateBatch($this->segments(1), 'en', 'es');

        $this->assertStringContainsString('http_429', (string) $result->error);
        $this->assertTrue((new ProviderCircuit)->isOpen('deepl'));
        $this->assertSame(ProviderError::THROTTLED, (new ProviderCircuit)->reason('deepl'));
    }

    public function test_an_expired_circuit_is_a_probe(): void
    {
        (new ProviderCircuit)->trip('deepl', ProviderError::QUOTA);
        Carbon::setTestNow(now()->addHours(2));

        $this->queueQuota();

        $result = $this->provider()->translateBatch($this->segments(1), 'en', 'es');

        $this->assertSame(1, $result->request_count);
        $this->assertTrue((new ProviderCircuit)->isOpen('deepl'));
    }
}
