<?php

namespace Localepro\Statamic;

use Illuminate\Contracts\Http\Kernel;
use Localepro\Statamic\Cache\TranslationCache;
use Localepro\Statamic\Connectors\ConnectorCredentials;
use Localepro\Statamic\Contracts\Hasher;
use Localepro\Statamic\Contracts\HttpTransport;
use Localepro\Statamic\Contracts\Logger;
use Localepro\Statamic\Contracts\Segmenter;
use Localepro\Statamic\Database\SegmentRepository;
use Localepro\Statamic\Database\TranslationRepository;
use Localepro\Statamic\HTML\HtmlSegmenter;
use Localepro\Statamic\Http\LaravelTransport;
use Localepro\Statamic\Http\Middleware\TranslateResponse;
use Localepro\Statamic\Language\LanguageConfigRepository;
use Localepro\Statamic\Providers\DeepLTranslationProvider;
use Localepro\Statamic\Providers\GoogleCloudTranslationProvider;
use Localepro\Statamic\Providers\MachineTranslationProviderResolver;
use Localepro\Statamic\Providers\MicrosoftTranslationProvider;
use Localepro\Statamic\Providers\ProviderCircuit;
use Localepro\Statamic\Providers\SpendGuard;
use Localepro\Statamic\Providers\TranslationBatcher;
use Localepro\Statamic\Support\LaravelLogger;
use Localepro\Statamic\Support\MetricsCollector;
use Localepro\Statamic\Support\RequestContext;
use Localepro\Statamic\Support\SegmentDeduplicator;
use Localepro\Statamic\Support\Sha256Hasher;
use Localepro\Statamic\Support\TextNormalizer;
use Localepro\Statamic\Support\UsageTracker;
use Localepro\Statamic\Translation\TranslationService;
use Statamic\Providers\AddonServiceProvider;

class ServiceProvider extends AddonServiceProvider
{
    public function register()
    {
        parent::register();

        $this->mergeConfigFrom(__DIR__ . '/../config/localepro.php', 'localepro');

        $this->app->singleton(Logger::class, LaravelLogger::class);
        $this->app->singleton(HttpTransport::class, LaravelTransport::class);
        $this->app->singleton(Hasher::class, Sha256Hasher::class);
        $this->app->singleton(TextNormalizer::class);
        $this->app->singleton(MetricsCollector::class);
        $this->app->singleton(RequestContext::class);
        $this->app->singleton(ConnectorCredentials::class);
        $this->app->singleton(LanguageConfigRepository::class);
        $this->app->singleton(ProviderCircuit::class);
        $this->app->singleton(UsageTracker::class);
        $this->app->singleton(TranslationBatcher::class);
        $this->app->singleton(TranslationCache::class);
        $this->app->singleton(SegmentRepository::class);
        $this->app->singleton(TranslationRepository::class);
        $this->app->singleton(SegmentDeduplicator::class);
        $this->app->singleton(Segmenter::class, HtmlSegmenter::class);

        $this->app->singleton(SpendGuard::class, fn ($app) => new SpendGuard(
            $app->make(LanguageConfigRepository::class),
            $app->make(UsageTracker::class)
        ));

        $this->app->singleton(MachineTranslationProviderResolver::class, function ($app) {
            $credentials = $app->make(ConnectorCredentials::class);
            $batcher     = $app->make(TranslationBatcher::class);
            $transport   = $app->make(HttpTransport::class);
            $logger      = $app->make(Logger::class);
            $circuit     = $app->make(ProviderCircuit::class);
            $config      = $app->make(LanguageConfigRepository::class);

            return new MachineTranslationProviderResolver(
                [
                    new DeepLTranslationProvider($credentials, $batcher, $transport, $logger, circuit: $circuit, config: $config),
                    new GoogleCloudTranslationProvider($credentials, $batcher, $transport, $logger, circuit: $circuit),
                    new MicrosoftTranslationProvider($credentials, $batcher, $transport, $logger, circuit: $circuit, config: $config),
                ],
                $config,
                $logger
            );
        });

        // Scoped, not shared: a long-running server (Octane, queue workers) must not carry
        // one request's lock state or metrics into the next.
        $this->app->scoped(TranslationService::class, fn ($app) => new TranslationService(
            $app->make(Segmenter::class),
            $app->make(SegmentDeduplicator::class),
            $app->make(TranslationCache::class),
            $app->make(SegmentRepository::class),
            $app->make(TranslationRepository::class),
            $app->make(MachineTranslationProviderResolver::class),
            $app->make(LanguageConfigRepository::class),
            $app->make(Logger::class),
            $app->make(MetricsCollector::class),
            $app->make(SpendGuard::class),
            $app->make(UsageTracker::class)
        ));
    }

    public function bootAddon()
    {
        $this->publishes([
            __DIR__ . '/../config/localepro.php' => config_path('localepro.php'),
        ], 'localepro-config');

        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        // Global, and first: the language segment has to be gone before Statamic routes the request.
        $this->app->make(Kernel::class)->prependMiddleware(TranslateResponse::class);
    }
}
