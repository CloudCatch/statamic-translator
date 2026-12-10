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
use Localepro\Statamic\Database\PageModeRepository;
use Localepro\Statamic\Database\SlugIndexRepository;
use Localepro\Statamic\Frontend\Flags;
use Localepro\Statamic\Frontend\FloatingSwitcher;
use Localepro\Statamic\Frontend\Switcher;
use Localepro\Statamic\Frontend\SwitcherAssets;
use Localepro\Statamic\Frontend\SwitcherRenderer;
use Localepro\Statamic\HTML\HtmlSegmenter;
use Localepro\Statamic\HTML\LinkRewriter;
use Localepro\Statamic\Routing\ExcludedPaths;
use Localepro\Statamic\Routing\Router;
use Localepro\Statamic\Routing\SubjectResolver;
use Localepro\Statamic\Http\LaravelTransport;
use Localepro\Statamic\Http\Middleware\RedirectToPreferredLanguage;
use Localepro\Statamic\Http\Middleware\TranslateResponse;
use Localepro\Statamic\Console\SlugCommand;
use Localepro\Statamic\Console\WarmCommand;
use Localepro\Statamic\Listeners\WarmSavedEntry;
use Localepro\Statamic\Queue\PageWarmer;
use Localepro\Statamic\Console\SlugsCommand;
use Localepro\Statamic\Language\SlugService;
use Localepro\Statamic\Listeners\KeepSlugsInStep;
use Localepro\Statamic\Routing\LanguageRedirector;
use Localepro\Statamic\Listeners\InvalidateTranslatedPages;
use Localepro\Statamic\StaticCaching\LanguageAwareApplicationCacher;
use Localepro\Statamic\StaticCaching\LanguageAwareFileCacher;
use Localepro\Statamic\StaticCaching\StaticPages;
use Statamic\Events\UrlInvalidated;
use Statamic\Facades\StaticCache;
use Statamic\StaticCaching\Cachers\Writer;
use Statamic\Events\EntryDeleted;
use Statamic\Events\EntrySaved;
use Statamic\Events\TermDeleted;
use Statamic\Events\TermSaved;
use Localepro\Statamic\SEO\SeoManager;
use Localepro\Statamic\Tags\Localepro as LocaleproTag;
use Localepro\Statamic\View\Components\Switcher as SwitcherComponent;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Route;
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
use Localepro\Statamic\Cache\Invalidator;
use Localepro\Statamic\Memory\MemoryDoctor;
use Localepro\Statamic\Memory\MemoryExporter;
use Localepro\Statamic\Memory\MemoryFormats;
use Localepro\Statamic\Memory\MemoryImporter;
use Localepro\Statamic\Support\CpAccess;
use Statamic\Facades\CP\Nav;
use Statamic\Facades\Permission;
use Statamic\Providers\AddonServiceProvider;

class ServiceProvider extends AddonServiceProvider
{
    protected $tags = [
        LocaleproTag::class,
    ];

    protected $routes = [
        'cp' => __DIR__ . '/../routes/cp.php',
    ];

    protected $vite = [
        'input'           => ['resources/js/addon.js'],
        'publicDirectory' => 'resources/dist',
    ];

    protected $commands = [
        SlugCommand::class,
        SlugsCommand::class,
        WarmCommand::class,
    ];

    protected $listen = [
        EntrySaved::class   => [KeepSlugsInStep::class, WarmSavedEntry::class],
        EntryDeleted::class => [KeepSlugsInStep::class],
        TermSaved::class    => [KeepSlugsInStep::class],
        TermDeleted::class  => [KeepSlugsInStep::class],
        UrlInvalidated::class => [InvalidateTranslatedPages::class],
        \Illuminate\Mail\Events\MessageSending::class => [\Localepro\Statamic\Mail\MailTranslator::class],
    ];

    public function register()
    {
        parent::register();

        // As soon as the manager exists, before anything asks it for a cacher: once a driver is built
        // it is kept, and a late registration would never be used.
        $this->app->afterResolving(\Statamic\StaticCaching\StaticCacheManager::class, fn ($manager) => $this->registerStaticCaching($manager));

        $this->mergeConfigFrom(__DIR__ . '/../config/localepro.php', 'localepro');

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
        $this->app->scoped(\Localepro\Statamic\Mail\InternalRecipients::class);
        $this->app->scoped(\Localepro\Statamic\Mail\RecipientLocale::class);
        $this->app->scoped(\Localepro\Statamic\Mail\MailTranslator::class);
        $this->app->scoped(\Localepro\Statamic\Json\JsonRules::class);
        $this->app->scoped(\Localepro\Statamic\Json\JsonTranslator::class);
        $this->app->scoped(\Localepro\Statamic\Translation\DynamicResponses::class);

        $this->app->scoped(\Localepro\Statamic\Frontend\ClientRedirect::class, fn ($app) => new \Localepro\Statamic\Frontend\ClientRedirect(
            $app->make(LanguageConfigRepository::class),
            $app->make(RequestContext::class),
            $app->make(Router::class),
            $app->make(ExcludedPaths::class),
            __DIR__ . '/../resources/frontend'
        ));
        $this->app->scoped(SwitcherAssets::class, fn () => new SwitcherAssets(__DIR__ . '/../resources/frontend'));
        $this->app->scoped(Flags::class, fn ($app) => new Flags(
            $app->make(LanguageConfigRepository::class),
            __DIR__ . '/../resources/flags/',
            rtrim(url('/!/localepro/flags'), '/') . '/'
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
            __DIR__ . '/../config/localepro.php' => config_path('localepro.php'),
        ], 'localepro-config');

        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');
        $this->loadRoutesFrom(__DIR__ . '/../routes/web.php');

        Blade::component('localepro-switcher', SwitcherComponent::class);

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
            Permission::group('localepro', 'LocalePro', function () {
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
                ['Translations', 'localepro.translations.index', CpAccess::VIEW],
                ['URLs', 'localepro.urls.index', CpAccess::SLUGS],
                ['Settings', 'localepro.settings.show', CpAccess::SETTINGS],
                ['Tools', 'localepro.tools.show', CpAccess::TOOLS],
            ] as [$label, $route, $permission]) {
                if (CpAccess::can($permission)) {
                    $children[] = $nav->item($label)->route($route);
                }
            }

            $nav->content('LocalePro')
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
            CpAccess::can(CpAccess::VIEW)     => 'localepro.translations.index',
            CpAccess::can(CpAccess::SLUGS)    => 'localepro.urls.index',
            CpAccess::can(CpAccess::SETTINGS) => 'localepro.settings.show',
            default                           => 'localepro.tools.show',
        };
    }

    /**
     * Statamic's static cachers, taught to key pages by the address a visitor asked for.
     */
    private function registerStaticCaching($manager): void
    {
        $manager->extend('application', function ($app, array $config) {
            return new LanguageAwareApplicationCacher($this->cacheStore(), $config);
        });

        $manager->extend('file', function ($app, array $config) {
            return new LanguageAwareFileCacher(new Writer($config['permissions'] ?? []), $this->cacheStore(), $config);
        });
    }
}
