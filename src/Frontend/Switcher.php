<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Frontend;

use CloudCatch\StatamicTranslator\Database\SlugIndexRepository;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Routing\ExcludedPaths;
use CloudCatch\StatamicTranslator\Routing\Router;
use CloudCatch\StatamicTranslator\Routing\SubjectResolver;
use CloudCatch\StatamicTranslator\Support\Escape;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\Locales;
use CloudCatch\StatamicTranslator\Support\RequestContext;
use Statamic\Contracts\Entries\Entry;
use Statamic\Contracts\Taxonomies\Term;

/**
 * The language switcher: an Antlers tag, a Blade component and a PHP API.
 *
 * This class answers what the links are. {@see SwitcherRenderer} answers what they look like,
 * and {@see SwitcherOptions} answers what a placement asked for, so that no placement is in a
 * position to invent its own version of either.
 */
final class Switcher
{
    /**
     * Routes already worked out this request, keyed by what they depend on.
     *
     * A page can hold a switcher in its header, another in its content and a third in its
     * footer, and the routes are the same every time.
     *
     * @var array<string, array<int, array{locale:string, lang:string, url:string, current:bool}>>
     */
    private array $routes = [];

    /** How many switchers this request has rendered, read by the corner switcher. */
    private int $rendered = 0;

    public function __construct(
        private readonly RequestContext $context,
        private readonly Router $router,
        private readonly LanguageConfigRepository $config,
        private readonly SwitcherRenderer $renderer,
        private readonly ExcludedPaths $excluded,
        private readonly SubjectResolver $resolver
    ) {
    }

    /**
     * The valid language links for the current request.
     *
     * @param string|null $labelStyle How to name each language, or null for the site default.
     * @return array<int, array{locale:string, lang:string, label:string, label_html:string, label_lang:?string, url:string, current:bool}>
     */
    public function links(?string $labelStyle = null): array
    {
        $style = $labelStyle ?? (string) $this->config->all()['switcher_labels'];
        $links = [];

        foreach ($this->routes() as $route) {
            $links[] = array_merge($route, $this->naming($route['locale'], $style));
        }

        /**
         * Filter the language links a switcher is about to show.
         *
         * @param array<int, array<string, mixed>> $links Language links, in display order.
         * @param string $style Label style the links were named for.
         */
        return (array) Hooks::filter('translator_switcher_links', $links, $style);
    }

    /**
     * Render for a template, where nobody passed any attributes.
     *
     * @param array<string, mixed> $overrides Options the template chose to set.
     */
    public function template(array $overrides = []): string
    {
        return $this->show($overrides, SwitcherOptions::PLACEMENT_TEMPLATE);
    }

    /**
     * Render for the corner of the page.
     *
     * @param array<string, mixed> $overrides
     */
    public function floating(array $overrides = []): string
    {
        return $this->show($overrides, SwitcherOptions::PLACEMENT_FLOATING);
    }

    /**
     * A switcher as it would render with these defaults, for the settings screen.
     *
     * The control panel has no page being read, so the links are the home page in each
     * language with the source language current. Everything else is the real thing: the same
     * option resolution, naming and renderer, so the preview cannot show a switcher the site
     * would not.
     */
    public function preview(string $layout, string $labels, string $flags = '', string $flagShape = ''): string
    {
        $config = array_merge(
            $this->config->all(),
            ['switcher_layout' => $layout, 'switcher_labels' => $labels],
            $flags === '' ? [] : ['switcher_flags' => $flags],
            $flagShape === '' ? [] : ['switcher_flag_shape' => $flagShape]
        );

        $options = SwitcherOptions::resolve([], SwitcherOptions::PLACEMENT_TEMPLATE, $config);
        $source  = $this->config->source();
        $home    = url('/');
        $links   = [];

        foreach (array_merge([$source], $this->config->enabled()) as $locale) {
            $links[] = array_merge([
                'locale'  => $locale,
                'lang'    => Locales::bcp47($locale),
                'url'     => $locale === $source ? $home : $this->router->translatedUrl($home, $locale),
                'current' => $locale === $source,
            ], $this->naming($locale, $options->label_style));
        }

        return $this->renderer->render($links, $options);
    }

    /**
     * Whether anything has already rendered a switcher on this request.
     */
    public function hasRendered(): bool
    {
        return $this->rendered > 0;
    }

    public function reset(): void
    {
        $this->routes   = [];
        $this->rendered = 0;
    }

    /**
     * Settle the options for a placement and hand the links to the renderer.
     *
     * @param array<string, mixed> $overrides
     */
    private function show(array $overrides, string $placement): string
    {
        // A rule that hides the switcher hides all of it, in every placement: half a switcher
        // is a page that offers one language and denies the rest.
        if ($this->context->hideSwitcher()) {
            return '';
        }

        $options = SwitcherOptions::resolve($overrides, $placement, $this->config->all());
        $markup  = $this->renderer->render($this->links($options->label_style), $options);

        // Counted only when something was printed: a placement that rendered nothing has
        // not offered anybody a language.
        if ($markup !== '' && $placement !== SwitcherOptions::PLACEMENT_FLOATING) {
            ++$this->rendered;
        }

        return $markup;
    }

    /**
     * How one language should be named, in the forms each placement needs.
     *
     * `label_lang` is absent when the name carries an English suffix: `lang` describes the
     * whole of an element's text, so with "Español (Spanish)" it belongs on a span around the
     * endonym, not on the link.
     *
     * @return array{label:string, label_html:string, label_lang:?string}
     */
    private function naming(string $locale, string $style): array
    {
        $display = Locales::display($locale, $style);
        $text    = (string) $display['text'];
        $suffix  = isset($display['suffix']) ? (string) $display['suffix'] : '';
        $lang    = isset($display['lang']) ? (string) $display['lang'] : '';

        if ($suffix === '') {
            return [
                'label'      => $text,
                'label_html' => Escape::html($text),
                'label_lang' => $lang === '' ? null : $lang,
            ];
        }

        $html = $lang === ''
            ? Escape::html($text)
            : sprintf('<span lang="%1$s">%2$s</span>', Escape::attr($lang), Escape::html($text));

        return [
            'label'      => sprintf('%1$s (%2$s)', $text, $suffix),
            'label_html' => sprintf('%1$s (%2$s)', $html, Escape::html($suffix)),
            'label_lang' => null,
        ];
    }

    /**
     * Where each language is served from for this request, without any naming.
     *
     * Split from the naming because this is the part that costs something: a URL built per
     * language, and a rule checked for each. The style can differ between two switchers on one
     * page, so only the expensive half is worth remembering.
     *
     * @return array<int, array{locale:string, lang:string, url:string, current:bool}>
     */
    private function routes(): array
    {
        $source  = $this->config->source();
        $current = $this->context->current();
        $base    = $this->context->sourceUrl();
        $key     = $current . '|' . $base;

        if (isset($this->routes[$key])) {
            return $this->routes[$key];
        }

        $data       = $this->resolver->dataFor($base);
        $objectId   = $data === null ? '' : (string) $data->id();
        $objectType = $data instanceof Term ? SlugIndexRepository::TYPE_TERM : SlugIndexRepository::TYPE_ENTRY;
        $subject    = $this->excluded->subjectFromRequest($base);
        $routes     = [];

        foreach (array_merge([$source], $this->config->enabled()) as $locale) {
            if ($locale !== $source) {
                // Asked about this page's URL in that language, not about the page being
                // rendered: a rule can hide the shop in French while the visitor reads it in
                // Spanish.
                if ($this->excluded->serves404($base, $locale, $subject)) {
                    continue;
                }
            }

            $routes[] = [
                'locale'  => $locale,
                'lang'    => Locales::bcp47($locale),
                'url'     => $this->urlFor($locale, $source, $current, $base, $objectId, $objectType),
                'current' => $locale === $current,
            ];
        }

        return $this->routes[$key] = $routes;
    }

    /**
     * Where the link for one language goes.
     *
     * The page being read, when it lives on a site of its own, links to itself as it is addressed there.
     * A link to another domain carries the visitor's choice, since a cookie does not cross domains and
     * the language redirect would otherwise send them straight back.
     */
    private function urlFor(string $locale, string $source, string $current, string $base, string $objectId, string $objectType): string
    {
        $own = $this->context->ownUrl();

        if ($own !== '' && $locale === $current) {
            return $own;
        }

        $url = $locale === $source ? $base : $this->router->translatedUrl($base, $locale, $objectId, $objectType);

        return $this->router->withChoice($url, $locale);
    }
}
