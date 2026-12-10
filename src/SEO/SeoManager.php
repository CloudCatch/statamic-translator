<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\SEO;

use CloudCatch\StatamicTranslator\Database\SlugIndexRepository;
use CloudCatch\StatamicTranslator\HTML\HtmlProcessor;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Routing\ExcludedPaths;
use CloudCatch\StatamicTranslator\Routing\Router;
use CloudCatch\StatamicTranslator\Routing\SubjectResolver;
use CloudCatch\StatamicTranslator\Support\Escape;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\Locales;
use CloudCatch\StatamicTranslator\Support\RequestContext;
use Statamic\Contracts\Taxonomies\Term;

/**
 * Multilingual SEO signals: the `html` lang and dir attributes, hreflang alternates and
 * the browser-translation opt-out.
 *
 * Statamic has already rendered the page when this runs, so it works on the finished
 * document. The canonical URL is corrected by {@see \CloudCatch\StatamicTranslator\HTML\LinkRewriter},
 * which moves every page address in the head along with the ones in the body.
 */
final class SeoManager
{
    public function __construct(
        private readonly RequestContext $context,
        private readonly Router $router,
        private readonly LanguageConfigRepository $config,
        private readonly ExcludedPaths $excluded,
        private readonly SubjectResolver $resolver
    ) {
    }

    /**
     * Add the language signals to a finished document.
     */
    public function apply(string $html, string $headExtra = '', string $bodyExtra = ''): string
    {
        if (stripos($html, '</head>') === false) {
            return $html;
        }

        // Without target languages there are no signals to add, but a switcher's own files
        // still have to reach the page.
        if ($this->config->enabled() === []) {
            return $this->inject($html, $headExtra, $bodyExtra);
        }

        $translated = $this->context->isTranslated();
        $hreflang   = $this->hreflangMarkup();
        $optOut     = $translated && $this->skipBrowserTranslation() ? '<meta name="google" content="notranslate" />' . "\n" : '';

        $processor  = new HtmlProcessor($html);
        $sawHtml    = false;
        $hasHreflang = false;
        $headEnd    = false;
        $bodyDone   = $bodyExtra === '';

        while ($processor->nextToken()) {
            if ($processor->tokenType() !== HtmlProcessor::TAG) {
                continue;
            }

            $tag = $processor->tag();

            if ($processor->isTagCloser()) {
                if ($tag === 'HEAD' && ! $headEnd) {
                    $headEnd = true;
                    $insert  = ($hasHreflang ? '' : $hreflang) . $optOut . $headExtra;

                    if ($insert !== '') {
                        $processor->insertBefore($insert);
                    }

                    if ($bodyDone) {
                        // Nothing after the head matters here.
                        break;
                    }

                    continue;
                }

                if ($tag === 'BODY' && ! $bodyDone) {
                    $processor->insertBefore($bodyExtra);
                    $bodyDone = true;

                    if ($headEnd) {
                        break;
                    }
                }

                continue;
            }

            if ($tag === 'HTML' && ! $sawHtml) {
                $sawHtml = true;

                if ($translated) {
                    $this->languageAttributes($processor);
                }

                continue;
            }

            // Another tool already wrote alternates: leave the page's own claim alone.
            if ($tag === 'LINK' && strtolower((string) $processor->attribute('rel')) === 'alternate' && is_string($processor->attribute('hreflang'))) {
                $hasHreflang = true;
            }
        }

        return $processor->updatedHtml();
    }

    /**
     * Put markup at the end of the head and the end of the body, nothing else.
     */
    private function inject(string $html, string $headExtra, string $bodyExtra): string
    {
        if ($headExtra === '' && $bodyExtra === '') {
            return $html;
        }

        $processor = new HtmlProcessor($html);
        $headDone  = $headExtra === '';
        $bodyDone  = $bodyExtra === '';

        while ($processor->nextToken() && ! ($headDone && $bodyDone)) {
            if ($processor->tokenType() !== HtmlProcessor::TAG || ! $processor->isTagCloser()) {
                continue;
            }

            if ($processor->tag() === 'HEAD' && ! $headDone) {
                $processor->insertBefore($headExtra);
                $headDone = true;
            } elseif ($processor->tag() === 'BODY' && ! $bodyDone) {
                $processor->insertBefore($bodyExtra);
                $bodyDone = true;
            }
        }

        return $processor->updatedHtml();
    }

    /**
     * Force `lang` and `dir` to the language the page is actually in.
     *
     * Usually the language being read. A page an exclusion rule leaves untranslated is the
     * exception: its text is the source language whatever its address says, and announcing
     * otherwise misinforms a screen reader.
     */
    private function languageAttributes(HtmlProcessor $processor): void
    {
        $locale = $this->readingLocale();

        $processor->setOrAddAttribute('lang', Locales::bcp47($locale));
        $processor->setOrAddAttribute('dir', Locales::direction($locale));

        if ($this->skipBrowserTranslation() && $processor->attribute('translate') === null) {
            $processor->setOrAddAttribute('translate', 'no');
        }
    }

    /**
     * The `<link rel="alternate" hreflang>` set for the current page.
     */
    private function hreflangMarkup(): string
    {
        $source    = $this->config->source();
        $sourceUrl = $this->pageUrl();

        if ($sourceUrl === '') {
            return '';
        }

        $data       = $this->resolver->dataFor($sourceUrl);
        $objectId   = $data === null ? '' : (string) $data->id();
        $objectType = $data instanceof Term ? SlugIndexRepository::TYPE_TERM : SlugIndexRepository::TYPE_ENTRY;
        $subject    = $this->excluded->subjectFromRequest($sourceUrl);
        $links      = [$source => $sourceUrl];

        // A rule that only leaves the page untranslated, or redirects it, is not skipped: both of
        // those URLs answer, and an alternate may point at a page in another language or at a
        // redirect. Only a URL that is meant not to exist is left out.
        foreach ($this->config->enabled() as $locale) {
            if ($this->excluded->serves404($sourceUrl, $locale, $subject)) {
                continue;
            }

            $links[$locale] = $this->router->translatedUrl($sourceUrl, $locale, $objectId, $objectType);
        }

        // A page on a site of its own is its own alternate, at the address it really has.
        if ($this->context->ownUrl() !== '' && isset($links[$this->context->current()])) {
            $links[$this->context->current()] = $this->context->ownUrl();
        }

        $out = '';

        foreach ($links as $locale => $url) {
            $out .= sprintf(
                '<link rel="alternate" hreflang="%s" href="%s" />' . "\n",
                Escape::attr(Locales::bcp47((string) $locale)),
                Escape::url($url)
            );
        }

        // x-default points at the source language.
        return $out . sprintf('<link rel="alternate" hreflang="x-default" href="%s" />' . "\n", Escape::url($sourceUrl));
    }

    /**
     * The source-language address of the page, without its query string.
     */
    private function pageUrl(): string
    {
        $url = $this->context->sourceUrl();

        return explode('#', explode('?', $url, 2)[0], 2)[0];
    }

    private function readingLocale(): string
    {
        return $this->context->servesSourceText() ? $this->context->source() : $this->context->current();
    }

    private function skipBrowserTranslation(): bool
    {
        if (! $this->context->isTranslated() || $this->context->servesSourceText()) {
            return false;
        }

        return (bool) Hooks::filter('translator_disable_browser_translation', true);
    }
}
