<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Dto\TranslationRequest;
use CloudCatch\StatamicTranslator\Providers\TranslationProviderFallbackChain;
use CloudCatch\StatamicTranslator\Tests\Support\MockProvider;
use CloudCatch\StatamicTranslator\Tests\Support\RecordingLogger;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Providers\TranslationProviderFallbackChain
 */
final class TranslationProviderFallbackChainTest extends TestCase
{
    /**
     * Two requests keyed by id.
     *
     * @return array<string, TranslationRequest>
     */
    private function requests(): array
    {
        return [
            'hash-a' => new TranslationRequest('hash-a', 'Add to cart'),
            'hash-b' => new TranslationRequest('hash-b', 'Contact us'),
        ];
    }

    public function test_first_usable_provider_handles_everything(): void
    {
        $first = new MockProvider(true, 'deepl');
        $second = new MockProvider(true, 'google-translate');

        $chain = new TranslationProviderFallbackChain([$first, $second], new RecordingLogger);
        $result = $chain->translateBatch($this->requests(), 'en', 'es');

        $this->assertSame(1, $first->batch_calls);
        $this->assertSame(0, $second->batch_calls, 'The fallback must not be contacted when the first provider succeeds.');
        $this->assertSame('[es] Add to cart', $result->get('hash-a')->text);
        $this->assertSame('deepl', $result->get('hash-a')->provider);
        $this->assertSame([], $result->failed);
    }

    public function test_failure_falls_through_to_the_next_provider(): void
    {
        $failing = new MockProvider(true, 'deepl', [], true);
        $fallback = new MockProvider(true, 'google-translate');

        $chain = new TranslationProviderFallbackChain([$failing, $fallback], new RecordingLogger);
        $result = $chain->translateBatch($this->requests(), 'en', 'es');

        $this->assertSame(1, $failing->batch_calls);
        $this->assertSame(1, $fallback->batch_calls);
        $this->assertSame(2, $fallback->segments_requested, 'Only the unresolved segments are retried.');
        $this->assertSame('google-translate', $result->get('hash-b')->provider);
        $this->assertSame([], $result->failed);
    }

    public function test_unsupported_pairs_are_skipped_without_a_request(): void
    {
        $deepl = new MockProvider(true, 'deepl', ['hi']);
        $google = new MockProvider(true, 'google-translate');

        $chain = new TranslationProviderFallbackChain([$deepl, $google], new RecordingLogger);
        $result = $chain->translateBatch($this->requests(), 'en', 'hi');

        $this->assertSame(0, $deepl->batch_calls);
        $this->assertSame(1, $google->batch_calls);
        $this->assertSame('[hi] Add to cart', $result->get('hash-a')->text);
    }

    public function test_unavailable_providers_are_skipped(): void
    {
        $offline = new MockProvider(false, 'deepl');
        $chain = new TranslationProviderFallbackChain([$offline], new RecordingLogger);

        $result = $chain->translateBatch($this->requests(), 'en', 'es');

        $this->assertSame(0, $offline->batch_calls);
        $this->assertFalse($chain->isAvailable());
        $this->assertSame(['hash-a', 'hash-b'], $result->failed);
    }

    public function test_empty_chain_reports_everything_missing(): void
    {
        $chain = new TranslationProviderFallbackChain([], new RecordingLogger);
        $result = $chain->translateBatch($this->requests(), 'en', 'es');

        $this->assertFalse($chain->isAvailable());
        $this->assertFalse($chain->supports('en', 'es'));
        $this->assertSame(['hash-a', 'hash-b'], $result->failed);
        $this->assertFalse($result->hasResults());
    }

    public function test_partial_success_only_retries_the_gap(): void
    {
        $partial = new MockProvider(id: 'deepl', limit: 1);
        $fallback = new MockProvider(id: 'google-translate');

        $chain = new TranslationProviderFallbackChain([$partial, $fallback], new RecordingLogger);
        $result = $chain->translateBatch($this->requests(), 'en', 'es');

        $this->assertSame('deepl', $result->get('hash-a')->provider);
        $this->assertSame('google-translate', $result->get('hash-b')->provider);
        $this->assertSame(1, $fallback->segments_requested, 'Only the missing segment is sent to the fallback.');
        $this->assertSame(2, $result->request_count);
        $this->assertSame([], $result->failed);
    }
}
