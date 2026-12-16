<?php

namespace CloudCatch\StatamicTranslator;

use CloudCatch\StatamicTranslator\Cache\Invalidator;
use CloudCatch\StatamicTranslator\Cache\TranslationCache;
use CloudCatch\StatamicTranslator\Connectors\ConnectorCredentials;
use CloudCatch\StatamicTranslator\Console\SlugCommand;
use CloudCatch\StatamicTranslator\Console\SlugsCommand;
use CloudCatch\StatamicTranslator\Console\WarmCommand;
use CloudCatch\StatamicTranslator\Contracts\Hasher;
use CloudCatch\StatamicTranslator\Contracts\HttpTransport;
use CloudCatch\StatamicTranslator\Contracts\Logger;
use CloudCatch\StatamicTranslator\Contracts\Segmenter;
use CloudCatch\StatamicTranslator\Database\PageModeRepository;
use CloudCatch\StatamicTranslator\Database\SegmentRepository;
use CloudCatch\StatamicTranslator\Database\SlugIndexRepository;
use CloudCatch\StatamicTranslator\Database\TranslationRepository;
use CloudCatch\StatamicTranslator\Fieldtypes\TranslatorPanel;
use CloudCatch\StatamicTranslator\Frontend\ClientRedirect;
use CloudCatch\StatamicTranslator\Frontend\Flags;
use CloudCatch\StatamicTranslator\Frontend\FloatingSwitcher;
use CloudCatch\StatamicTranslator\Frontend\Switcher;
use CloudCatch\StatamicTranslator\Frontend\SwitcherAssets;
use CloudCatch\StatamicTranslator\Frontend\SwitcherRenderer;
use CloudCatch\StatamicTranslator\HTML\AutoRegions;
use CloudCatch\StatamicTranslator\HTML\HtmlSegmenter;
use CloudCatch\StatamicTranslator\HTML\LinkRewriter;
use CloudCatch\StatamicTranslator\Http\LaravelTransport;
use CloudCatch\StatamicTranslator\Http\Middleware\RedirectToPreferredLanguage;
use CloudCatch\StatamicTranslator\Http\Middleware\TranslateResponse;
use CloudCatch\StatamicTranslator\Json\JsonRules;
use CloudCatch\StatamicTranslator\Json\JsonTranslator;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Language\SlugService;
use CloudCatch\StatamicTranslator\Listeners\AddTranslatorPanel;
use CloudCatch\StatamicTranslator\Listeners\InvalidateTranslatedPages;
use CloudCatch\StatamicTranslator\Listeners\KeepSlugsInStep;
use CloudCatch\StatamicTranslator\Listeners\WarmSavedEntry;
use CloudCatch\StatamicTranslator\Mail\InternalRecipients;
use CloudCatch\StatamicTranslator\Mail\MailTranslator;
use CloudCatch\StatamicTranslator\Mail\RecipientLocale;
use CloudCatch\StatamicTranslator\Memory\MemoryDoctor;
use CloudCatch\StatamicTranslator\Memory\MemoryExporter;
use CloudCatch\StatamicTranslator\Memory\MemoryFormats;
use CloudCatch\StatamicTranslator\Memory\MemoryImporter;
use CloudCatch\StatamicTranslator\Multisite\EntryTranslator;
use CloudCatch\StatamicTranslator\Multisite\LocalizedSites;
use CloudCatch\StatamicTranslator\Providers\DeepLTranslationProvider;
use CloudCatch\StatamicTranslator\Providers\GoogleCloudTranslationProvider;
use CloudCatch\StatamicTranslator\Providers\MachineTranslationProviderResolver;
use CloudCatch\StatamicTranslator\Providers\MicrosoftTranslationProvider;
use CloudCatch\StatamicTranslator\Providers\ProviderCircuit;
use CloudCatch\StatamicTranslator\Providers\SpendGuard;
use CloudCatch\StatamicTranslator\Providers\TranslationBatcher;
use CloudCatch\StatamicTranslator\Queue\PageWarmer;
use CloudCatch\StatamicTranslator\Routing\ExcludedPaths;
use CloudCatch\StatamicTranslator\Routing\LanguageRedirector;
use CloudCatch\StatamicTranslator\Routing\Router;
use CloudCatch\StatamicTranslator\Routing\SubjectResolver;
use CloudCatch\StatamicTranslator\SEO\SeoManager;
use CloudCatch\StatamicTranslator\StaticCaching\LanguageAwareApplicationCacher;
use CloudCatch\StatamicTranslator\StaticCaching\LanguageAwareFileCacher;
use CloudCatch\StatamicTranslator\StaticCaching\StaticPages;
use CloudCatch\StatamicTranslator\Support\CpAccess;
use CloudCatch\StatamicTranslator\Support\LaravelLogger;
use CloudCatch\StatamicTranslator\Support\MetricsCollector;
use CloudCatch\StatamicTranslator\Support\RequestContext;
use CloudCatch\StatamicTranslator\Support\SegmentDeduplicator;
use CloudCatch\StatamicTranslator\Support\Sha256Hasher;
use CloudCatch\StatamicTranslator\Support\TextNormalizer;
use CloudCatch\StatamicTranslator\Support\UsageTracker;
use CloudCatch\StatamicTranslator\Tags\Translator as TranslatorTag;
use CloudCatch\StatamicTranslator\Translation\DynamicResponses;
use CloudCatch\StatamicTranslator\Translation\TranslationService;
use CloudCatch\StatamicTranslator\View\Components\Switcher as SwitcherComponent;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
use Statamic\Events\EntryBlueprintFound;
use Statamic\Events\EntryDeleted;
use Statamic\Events\EntrySaved;
use Statamic\Events\TermDeleted;
use Statamic\Events\TermSaved;
use Statamic\Events\UrlInvalidated;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Permission;
use Statamic\Providers\AddonServiceProvider;
use Statamic\StaticCaching\Cachers\Writer;
use Statamic\StaticCaching\StaticCacheManager;

class ServiceProvider extends AddonServiceProvider
{
    protected $tags = [
        TranslatorTag::class,
    ];

    protected $routes = [
        'cp' => __DIR__.'/../routes/cp.php',
    ];

    protected $vite = [
        'input' => ['resources/js/addon.js'],
        'publicDirectory' => 'resources/dist',
    ];

    protected $commands = [
        SlugCommand::class,
        SlugsCommand::class,
        WarmCommand::class,
    ];

    protected $fieldtypes = [
        TranslatorPanel::class,
    ];

    protected $listen = [
        EntryBlueprintFound::class => [AddTranslatorPanel::class],
        EntrySaved::class => [KeepSlugsInStep::class, WarmSavedEntry::class],
        EntryDeleted::class => [KeepSlugsInStep::class],
        TermSaved::class => [KeepSlugsInStep::class],
        TermDeleted::class => [KeepSlugsInStep::class],
        UrlInvalidated::class => [InvalidateTranslatedPages::class],
        MessageSending::class => [MailTranslator::class],
    ];

    public function register()
    {
        parent::register();

        // As soon as the manager exists, before anything asks it for a cacher: once a driver is built
        // it is kept, and a late registration would never be used.
        $this->app->afterResolving(StaticCacheManager::class, fn ($manager) => $this->registerStaticCaching($manager));

        $this->mergeConfigFrom(__DIR__.'/../config/translator.php', 'translator');

        $this->app->singleton(Logger::class, LaravelLogger::class);
        $this->app->singleton(HttpTransport::class, LaravelTransport::class);
        $this->app->singleton(Hasher::class, Sha256Hasher::class);
        $this->app->singleton(TextNormalizer::class);
        $this->app->scoped(MetricsCollector::class);
        $this->app->scoped(RequestContext::class);
        $this->app->scoped(ConnectorCredentials::class);
        $this->app->scoped(LanguageConfigRepository::class);
        $this->app->scoped(ProviderCircuit::class);
        $this->app->scoped(UsageTracker::class);
        $this->app->scoped(TranslationBatcher::class);
        $this->app->scoped(TranslationCache::class);
        $this->app->scoped(SegmentRepository::class);
        $this->app->scoped(TranslationRepository::class);
        $this->app->scoped(SegmentDeduplicator::class);
        $this->app->scoped(Segmenter::class, HtmlSegmenter::class);
        $this->app->scoped(SlugIndexRepository::class);
        $this->app->scoped(PageModeRepository::class);
        $this->app->singleton(AutoRegions::class);
        $this->app->singleton(LocalizedSites::class);
        $this->app->scoped(EntryTranslator::class);
        $this->app->scoped(SubjectResolver::class);
        $this->app->scoped(ExcludedPaths::class);
        $this->app->scoped(Router::class);
        $this->app->scoped(LinkRewriter::class);
        $this->app->scoped(SeoManager::class);
        $this->app->scoped(SlugService::class);
        $this->app->scoped(StaticPages::class);
        $this->app->scoped(PageWarmer::class);
        $this->app->scoped(Invalidator::class);
        $this->app->scoped(MemoryFormats::class);
        $this->app->scoped(MemoryExporter::class);
        $this->app->scoped(MemoryImporter::class);
        $this->app->scoped(MemoryDoctor::class);
        $this->app->scoped(LanguageRedirector::class);
        $this->app->scoped(InternalRecipients::class);
        $this->app->scoped(RecipientLocale::class);
        $this->app->scoped(MailTranslator::class);
        $this->app->scoped(JsonRules::class);
        $this->app->scoped(JsonTranslator::class);
        $this->app->scoped(DynamicResponses::class);

        $this->app->scoped(ClientRedirect::class, fn ($app) => new ClientRedirect(
            $app->make(LanguageConfigRepository::class),
            $app->make(RequestContext::class),
            $app->make(Router::class),
            $app->make(ExcludedPaths::class),
            __DIR__.'/../resources/frontend'
        ));
        $this->app->scoped(SwitcherAssets::class, fn () => new SwitcherAssets(__DIR__.'/../resources/frontend'));
        $this->app->scoped(Flags::class, fn ($app) => new Flags(
            $app->make(LanguageConfigRepository::class),
            __DIR__.'/../resources/flags/',
            rtrim(url('/!/translator/flags'), '/').'/'
        ));
        $this->app->scoped(SwitcherRenderer::class, fn ($app) => new SwitcherRenderer(
            $app->make(SwitcherAssets::class),
            $app->make(Flags::class)
        ));
        $this->app->scoped(Switcher::class);
        $this->app->scoped(FloatingSwitcher::class);

        $this->app->scoped(SpendGuard::class, fn ($app) => new SpendGuard(
            $app->make(LanguageConfigRepository::class),
            $app->make(UsageTracker::class)
        ));

        $this->app->scoped(MachineTranslationProviderResolver::class, function ($app) {
            $credentials = $app->make(ConnectorCredentials::class);
            $batcher = $app->make(TranslationBatcher::class);
            $transport = $app->make(HttpTransport::class);
            $logger = $app->make(Logger::class);
            $circuit = $app->make(ProviderCircuit::class);
            $config = $app->make(LanguageConfigRepository::class);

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

        // Everything that remembers anything is scoped, not shared: a long-running server (Octane,
        // queue workers) must not carry one request's settings, memos or metrics into the next.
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
            __DIR__.'/../config/translator.php' => config_path('translator.php'),
        ], 'translator-config');

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');

        Blade::component('translator-switcher', SwitcherComponent::class);

        $this->registerControlPanel();

        // The language choice is public and read by browser script; encrypting it would hide it from both.
        EncryptCookies::except(LanguageRedirector::COOKIE);

        // Inside the web groups, after the session has started: "is this visitor signed in?" cannot be asked earlier.
        $router = $this->app['router'];

        foreach (['web', 'statamic.web'] as $group) {
            if (array_key_exists($group, $router->getMiddlewareGroups())) {
                $router->pushMiddlewareToGroup($group, RedirectToPreferredLanguage::class);
            }
        }

        // Global, and first: the language segment has to be gone before Statamic routes the request.
        $this->app->make(Kernel::class)->prependMiddleware(TranslateResponse::class);
    }

    /**
     * The control panel's menu and the permissions that gate it.
     */
    private function registerControlPanel(): void
    {
        Permission::extend(function () {
            Permission::group('translator', 'Statamic Translator', function () {
                Permission::register(CpAccess::VIEW)->label('View translations');
                Permission::register(CpAccess::EDIT)->label('Edit, lock and regenerate translations');
                Permission::register(CpAccess::SLUGS)->label('Manage translated URLs');
                Permission::register(CpAccess::SETTINGS)->label('Manage settings');
                Permission::register(CpAccess::TOOLS)->label('Use usage, import and export tools');
            });
        });

        Nav::extend(function ($nav) {
            if (! CpAccess::canSeeAnything()) {
                return;
            }

            $children = [];

            foreach ([
                ['Translations', 'translator.translations.index', CpAccess::VIEW],
                ['URLs', 'translator.urls.index', CpAccess::SLUGS],
                ['Settings', 'translator.settings.show', CpAccess::SETTINGS],
                ['Tools', 'translator.tools.show', CpAccess::TOOLS],
            ] as [$label, $route, $permission]) {
                if (CpAccess::can($permission)) {
                    $children[] = $nav->item($label)->route($route);
                }
            }

            $nav->content('Translator')
                ->section('Tools')
                ->route($this->firstRoute())
                ->icon('globe-arrow')
                ->children($children);
        });
    }

    /**
     * The route name behind the first menu entry, so the parent opens the first page the user may see.
     */
    private function firstRoute(): string
    {
        return match (true) {
            CpAccess::can(CpAccess::VIEW) => 'translator.translations.index',
            CpAccess::can(CpAccess::SLUGS) => 'translator.urls.index',
            CpAccess::can(CpAccess::SETTINGS) => 'translator.settings.show',
            default => 'translator.tools.show',
        };
    }

    /**
     * Statamic's static cachers, taught to key pages by the address a visitor asked for.
     */
    private function registerStaticCaching(StaticCacheManager $manager): void
    {
        $manager->extend('application', function ($app, array $config) use ($manager) {
            return new LanguageAwareApplicationCacher($manager->cacheStore(), $config);
        });

        $manager->extend('file', function ($app, array $config) use ($manager) {
            return new LanguageAwareFileCacher(new Writer($config['permissions'] ?? []), $manager->cacheStore(), $config);
        });
    }
}
