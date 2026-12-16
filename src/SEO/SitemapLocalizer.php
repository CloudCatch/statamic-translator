<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\SEO;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Routing\ExcludedPaths;
use CloudCatch\StatamicTranslator\Routing\Router;
use CloudCatch\StatamicTranslator\Routing\SubjectResolver;
use CloudCatch\StatamicTranslator\Support\Locales;
use DOMDocument;
use DOMElement;
use Statamic\Contracts\Taxonomies\Term;

/**
 * Tells search engines about every language of every page in a sitemap.
 *
 * Each address in the sitemap gains `xhtml:link` alternates for every language it exists in, and each
 * translated address is listed too, carrying the same set. A page a rule or a page setting removes from a
 * language is left out of that language entirely.
 */
final class SitemapLocalizer
{
    private const SITEMAP_NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';

    private const XHTML_NS = 'http://www.w3.org/1999/xhtml';

    public function __construct(
        private readonly LanguageConfigRepository $config,
        private readonly Router $router,
        private readonly ExcludedPaths $excluded,
        private readonly SubjectResolver $resolver
    ) {}

    public static function isSitemapPath(string $path): bool
    {
        return preg_match('#/sitemap[^/]*\.xml$#i', $path) === 1;
    }

    public function localize(string $xml): string
    {
        $locales = $this->config->enabled();

        if ($locales === [] || ! str_contains($xml, '<urlset')) {
            return $xml;
        }

        $doc = new DOMDocument('1.0', 'UTF-8');
        $doc->preserveWhiteSpace = false;
        $doc->formatOutput = true;

        if (! @$doc->loadXML($xml)) {
            return $xml;
        }

        $root = $doc->documentElement;

        if ($root === null || $root->localName !== 'urlset') {
            return $xml;
        }

        $root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xhtml', self::XHTML_NS);

        $source = $this->config->source();
        $urls = [];

        foreach ($root->getElementsByTagNameNS(self::SITEMAP_NS, 'url') as $url) {
            $urls[] = $url;
        }

        foreach ($urls as $url) {
            $loc = $this->child($url, 'loc');

            if ($loc === null || $this->router->hasLocalePrefix((string) parse_url(trim($loc->textContent), PHP_URL_PATH))) {
                continue;
            }

            $address = trim($loc->textContent);
            $data = $this->resolver->dataFor($address);
            $links = [$source => $address];

            foreach ($locales as $locale) {
                if ($this->excluded->serves404($address, $locale)) {
                    continue;
                }

                $links[$locale] = $this->router->translatedUrl($address, $locale, $data === null ? '' : (string) $data->id(), $data instanceof Term ? 'term' : 'entry');
            }

            $this->addAlternates($doc, $url, $links, $address);

            foreach ($links as $locale => $translated) {
                if ($locale === $source) {
                    continue;
                }

                $copy = $url->cloneNode(true);

                if (! $copy instanceof DOMElement) {
                    continue;
                }

                $this->child($copy, 'loc')->nodeValue = '';
                $this->child($copy, 'loc')->appendChild($doc->createTextNode($translated));
                $root->appendChild($copy);
            }
        }

        return (string) $doc->saveXML();
    }

    /**
     * @param  array<string, string>  $links  Locale => address.
     */
    private function addAlternates(DOMDocument $doc, DOMElement $url, array $links, string $default): void
    {
        foreach ($links as $locale => $address) {
            $link = $doc->createElementNS(self::XHTML_NS, 'xhtml:link');
            $link->setAttribute('rel', 'alternate');
            $link->setAttribute('hreflang', Locales::bcp47((string) $locale));
            $link->setAttribute('href', $address);
            $url->appendChild($link);
        }

        $x = $doc->createElementNS(self::XHTML_NS, 'xhtml:link');
        $x->setAttribute('rel', 'alternate');
        $x->setAttribute('hreflang', 'x-default');
        $x->setAttribute('href', $default);
        $url->appendChild($x);
    }

    private function child(DOMElement $parent, string $name): ?DOMElement
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMElement && $node->localName === $name) {
                return $node;
            }
        }

        return null;
    }
}
