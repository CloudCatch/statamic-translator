<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Providers;

use CloudCatch\StatamicTranslator\Contracts\Logger;
use CloudCatch\StatamicTranslator\Contracts\MachineTranslationProvider;
use CloudCatch\StatamicTranslator\Dto\TranslationBatchResult;
use CloudCatch\StatamicTranslator\Dto\TranslationRequest;

/**
 * Tries providers in order, asking each one only for what is still missing.
 *
 * Fallback is centralized here so no other class needs to know that DeepL comes
 * before Google. There is no retry loop: each provider gets one attempt, because
 * this can run inside a frontend request.
 */
final class TranslationProviderFallbackChain implements MachineTranslationProvider
{
    /**
     * Builds a chain from providers that have already been filtered for the pair.
     *
     * @param  MachineTranslationProvider[]  $providers  Providers in preference order.
     * @param  Logger  $logger  Logger.
     */
    public function __construct(
        private readonly array $providers,
        private readonly Logger $logger
    ) {}

    /**
     * {@inheritDoc}
     */
    public function getId(): string
    {
        return 'fallback-chain';
    }

    /**
     * {@inheritDoc}
     */
    public function getLabel(): string
    {
        $labels = [];
        foreach ($this->providers as $provider) {
            $labels[] = $provider->getLabel();
        }

        return implode(' → ', $labels);
    }

    /**
     * Providers in this chain.
     *
     * @return MachineTranslationProvider[]
     */
    public function providers(): array
    {
        return $this->providers;
    }

    /**
     * {@inheritDoc}
     */
    public function isAvailable(): bool
    {
        foreach ($this->providers as $provider) {
            if ($provider->isAvailable()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether at least one provider in the chain covers the language pair.
     *
     * @param  string  $source_locale  Source locale.
     * @param  string  $target_locale  Target locale.
     */
    public function supports(string $source_locale, string $target_locale): bool
    {
        foreach ($this->providers as $provider) {
            if ($provider->supports($source_locale, $target_locale)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Translate through each provider in turn, passing on only what still failed.
     *
     * @param  array<string, TranslationRequest>  $segments  Requests keyed by segment id (hash).
     * @param  string  $source_locale  Source locale.
     * @param  string  $target_locale  Target locale.
     */
    public function translateBatch(array $segments, string $source_locale, string $target_locale): TranslationBatchResult
    {
        $result = new TranslationBatchResult([], array_map('strval', array_keys($segments)));
        $pending = $segments;

        foreach ($this->providers as $provider) {
            if ($pending === []) {
                break;
            }

            if (! $provider->isAvailable() || ! $provider->supports($source_locale, $target_locale)) {
                continue;
            }

            $result = $result->merge($provider->translateBatch($pending, $source_locale, $target_locale));
            $pending = array_intersect_key($pending, array_flip($result->failed));

            if ($pending !== []) {
                $this->logger->debug(
                    'falling back to next translation provider',
                    [
                        'provider' => $provider->getId(),
                        'pair' => $source_locale.'>'.$target_locale,
                        'remaining' => count($pending),
                    ]
                );
            }
        }

        return $result;
    }
}
