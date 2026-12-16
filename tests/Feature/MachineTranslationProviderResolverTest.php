<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Providers\MachineTranslationProviderResolver;
use CloudCatch\StatamicTranslator\Tests\Support\MockProvider;
use CloudCatch\StatamicTranslator\Tests\Support\RecordingLogger;
use CloudCatch\StatamicTranslator\Tests\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Providers\MachineTranslationProviderResolver
 */
final class MachineTranslationProviderResolverTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv(MachineTranslationProviderResolver::ALLOWED_CONSTANT);
        parent::tearDown();
    }

    /**
     * Store the site configuration used by the resolver.
     *
     * @param  string  $mt_provider  Provider preference.
     */
    private function configure(string $mt_provider): void
    {
        $this->app['config']->set('translator.source', 'en');
        $this->app['config']->set('translator.enabled', ['es']);
        $this->app['config']->set('translator.mt_provider', $mt_provider);
    }

    /**
     * Build a resolver over the given providers.
     *
     * @param  array<int, MockProvider>  $providers  Providers in preference order.
     */
    private function resolver(array $providers): MachineTranslationProviderResolver
    {
        return new MachineTranslationProviderResolver(
            $providers,
            new LanguageConfigRepository,
            new RecordingLogger
        );
    }

    public function test_automatic_prefers_the_first_connected_provider(): void
    {
        $this->configure('auto');

        $deepl = new MockProvider(id: 'deepl');
        $google = new MockProvider(id: 'google-translate');

        $chain = $this->resolver([$deepl, $google])->resolve('en', 'es');

        $this->assertSame([$deepl, $google], $chain->providers());
        $this->assertSame('deepl', $chain->providers()[0]->getId());
    }

    public function test_automatic_skips_providers_that_are_not_connected(): void
    {
        $this->configure('auto');

        $deepl = new MockProvider(available: false, id: 'deepl');
        $google = new MockProvider(id: 'google-translate');

        $chain = $this->resolver([$deepl, $google])->resolve('en', 'es');

        $this->assertCount(1, $chain->providers());
        $this->assertSame('google-translate', $chain->providers()[0]->getId());
    }

    public function test_automatic_skips_providers_that_cannot_handle_the_pair(): void
    {
        $this->configure('auto');

        $deepl = new MockProvider(id: 'deepl', unsupported: ['hi']);
        $google = new MockProvider(id: 'google-translate');

        $chain = $this->resolver([$deepl, $google])->resolve('en', 'hi');

        $this->assertCount(1, $chain->providers());
        $this->assertSame('google-translate', $chain->providers()[0]->getId());
    }

    public function test_explicit_selection_does_not_fall_back_to_another_service(): void
    {
        $this->configure('google-translate');

        $deepl = new MockProvider(id: 'deepl');
        $google = new MockProvider(id: 'google-translate');

        $chain = $this->resolver([$deepl, $google])->resolve('en', 'es');

        $this->assertCount(1, $chain->providers());
        $this->assertSame('google-translate', $chain->providers()[0]->getId());
    }

    public function test_explicit_selection_of_an_unconfigured_provider_yields_no_chain(): void
    {
        $this->configure('deepl');

        $deepl = new MockProvider(available: false, id: 'deepl');
        $google = new MockProvider(id: 'google-translate');

        $chain = $this->resolver([$deepl, $google])->resolve('en', 'es');

        $this->assertSame([], $chain->providers());
        $this->assertFalse($chain->isAvailable(), 'An unconfigured explicit provider must fall back to source text, not another service.');
    }

    public function test_unknown_selection_yields_no_chain(): void
    {
        $this->configure('not-a-provider');

        $chain = $this->resolver([new MockProvider(id: 'deepl')])->resolve('en', 'es');

        $this->assertSame([], $chain->providers());
    }

    public function test_providers_can_be_looked_up_by_id(): void
    {
        $this->configure('auto');

        $deepl = new MockProvider(id: 'deepl');
        $resolver = $this->resolver([$deepl]);

        $this->assertSame($deepl, $resolver->get('deepl'));
        $this->assertNull($resolver->get('nope'));
    }

    public function test_default_configuration_is_automatic(): void
    {
        $resolver = $this->resolver([new MockProvider(id: 'deepl')]);

        $this->assertSame('auto', $resolver->selected());
    }

    public function test_an_allowed_list_hides_every_other_provider(): void
    {
        $this->configure('auto');
        putenv(MachineTranslationProviderResolver::ALLOWED_CONSTANT.'=google-translate, Microsoft-Translator');

        $resolver = $this->resolver(
            [
                new MockProvider(id: 'deepl'),
                new MockProvider(id: 'google-translate'),
                new MockProvider(id: 'microsoft-translator'),
            ]
        );

        $ids = array_map(static fn ($provider): string => $provider->getId(), $resolver->providers());

        $this->assertSame(['google-translate', 'microsoft-translator'], $ids);
        $this->assertNull($resolver->get('deepl'));
    }

    public function test_a_provider_outside_the_allowed_list_is_never_tried(): void
    {
        $this->configure('auto');
        putenv(MachineTranslationProviderResolver::ALLOWED_CONSTANT.'=google-translate');

        $deepl = new MockProvider(id: 'deepl');
        $google = new MockProvider(id: 'google-translate');

        $chain = $this->resolver([$deepl, $google])->resolve('en', 'es');

        $this->assertSame([$google], $chain->providers());
    }

    public function test_an_empty_allowed_list_means_no_limit(): void
    {
        putenv(MachineTranslationProviderResolver::ALLOWED_CONSTANT.'= , ');

        $this->assertNull(MachineTranslationProviderResolver::allowed());
    }
}
