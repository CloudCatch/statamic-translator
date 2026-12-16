<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Providers;

use CloudCatch\StatamicTranslator\Contracts\Logger;
use CloudCatch\StatamicTranslator\Contracts\MachineTranslationProvider;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Support\Environment;
use CloudCatch\StatamicTranslator\Support\Hooks;

/**
 * Decides which machine-translation provider handles a language pair.
 *
 * This is the only place provider identity is branched on. Everything else asks
 * for a provider and uses the returned chain, so new services (including a future
 * hosted one) only need to be added to the registered provider list.
 */
final class MachineTranslationProviderResolver
{
    public const AUTOMATIC = 'auto';

    /**
     * Environment variable or constant listing the only providers this site may use.
     *
     * Comma-separated provider ids, such as `google-translate,microsoft-translator`.
     * Unset or empty means every registered provider. A provider left off the
     * list is never offered, never tried and never sent text, even if a key for
     * it is saved -- so an organisation that may only use approved services can
     * say so in configuration instead of relying on nobody entering a key.
     */
    public const ALLOWED_CONSTANT = 'STATAMIC_TRANSLATOR_ALLOWED_PROVIDERS';

    /**
     * Holds the full provider registry the resolver picks from.
     *
     * @param  MachineTranslationProvider[]  $providers  Providers in automatic-mode preference order.
     * @param  LanguageConfigRepository  $config  Site configuration.
     * @param  Logger  $logger  Logger.
     */
    public function __construct(
        private readonly array $providers,
        private readonly LanguageConfigRepository $config,
        private readonly Logger $logger
    ) {}

    /**
     * All registered providers, in preference order.
     *
     * @return MachineTranslationProvider[]
     */
    public function providers(): array
    {
        /**
         * Filter the registered machine-translation providers.
         *
         * Providers are consulted in array order when the site uses automatic
         * provider selection.
         *
         * @param  MachineTranslationProvider[]  $providers  Registered providers.
         */
        $providers = (array) Hooks::filter('translator_machine_translation_providers', $this->providers);
        $allowed = self::allowed();

        return array_values(
            array_filter(
                $providers,
                static fn ($provider): bool => $provider instanceof MachineTranslationProvider
                    && ($allowed === null || in_array($provider->getId(), $allowed, true))
            )
        );
    }

    /**
     * Provider ids this site is limited to, or null when it is not limited.
     *
     * @return string[]|null
     */
    public static function allowed(): ?array
    {
        $value = Environment::get(self::ALLOWED_CONSTANT);

        if ($value === '') {
            $value = Environment::constant(self::ALLOWED_CONSTANT);
        }

        $ids = array_values(array_filter(array_map('trim', explode(',', strtolower($value)))));

        return $ids === [] ? null : $ids;
    }

    /**
     * A single provider by id.
     *
     * @param  string  $id  Provider id.
     */
    public function get(string $id): ?MachineTranslationProvider
    {
        foreach ($this->providers() as $provider) {
            if ($provider->getId() === $id) {
                return $provider;
            }
        }

        return null;
    }

    /**
     * The configured provider preference ("auto" or a provider id).
     */
    public function selected(): string
    {
        return (string) $this->config->all()['mt_provider'];
    }

    /**
     * Resolve the provider chain for a language pair.
     *
     * Automatic mode walks the registered providers in order and keeps every one
     * that is connected and supports the pair, so a failure or an unsupported pair
     * falls through to the next service and finally to the configured fallback
     * policy (source text).
     *
     * @param  string  $source_locale  Source locale.
     * @param  string  $target_locale  Target locale.
     */
    public function resolve(string $source_locale, string $target_locale): MachineTranslationProvider
    {
        $selected = $this->selected();

        if ($selected !== self::AUTOMATIC) {
            $provider = $this->get($selected);
            $usable = ($provider !== null && $provider->isAvailable() && $provider->supports($source_locale, $target_locale))
                ? [$provider]
                : [];

            if ($usable === []) {
                $this->logger->debug(
                    'selected translation provider unusable',
                    [
                        'provider' => $selected,
                        'pair' => $source_locale.'>'.$target_locale,
                    ]
                );
            }

            return new TranslationProviderFallbackChain($usable, $this->logger);
        }

        $chain = [];
        foreach ($this->providers() as $provider) {
            if ($provider->isAvailable() && $provider->supports($source_locale, $target_locale)) {
                $chain[] = $provider;
            }
        }

        return new TranslationProviderFallbackChain($chain, $this->logger);
    }
}
