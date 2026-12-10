<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Routing;

use Statamic\Contracts\Entries\Entry;
use Statamic\Contracts\Taxonomies\Term;
use Statamic\Facades\Collection;
use Statamic\Facades\Data;
use Statamic\Facades\Taxonomy;

/**
 * Works out what a source-language URL is, by asking Statamic.
 *
 * Lookups are remembered for the request: the switcher, hreflang and a
 * redirect can all ask about the same address in the same breath.
 */
class SubjectResolver
{
    /** @var array<string, ExclusionSubject> */
    private array $resolved = [];

    public function fromUrl(string $url): ExclusionSubject
    {
        if (isset($this->resolved[$url])) {
            return $this->resolved[$url];
        }

        return $this->resolved[$url] = $this->resolve($url);
    }

    /**
     * The entry or term a URL addresses, or null.
     */
    public function dataFor(string $url): Entry|Term|null
    {
        try {
            $found = Data::findByRequestUrl($this->absolute($url));
        } catch (\Throwable) {
            return null;
        }

        if ($found instanceof Entry || $found instanceof Term) {
            return $found;
        }

        return null;
    }

    private function resolve(string $url): ExclusionSubject
    {
        $data = $this->dataFor($url);

        if ($data instanceof Entry) {
            // A collection's index is usually an entry mounted at its address.
            foreach (Collection::all() as $collection) {
                if ($collection->mount()?->id() === $data->id()) {
                    return ExclusionSubject::forCollectionIndex($collection->handle(), $url);
                }
            }

            return ExclusionSubject::forEntry((string) $data->collectionHandle(), $url, (string) $data->id());
        }

        if ($data instanceof Term) {
            return ExclusionSubject::forTerm((string) $data->taxonomyHandle(), $url, (string) $data->id());
        }

        $path = $this->normalize((string) parse_url($url, PHP_URL_PATH));

        foreach (Taxonomy::all() as $taxonomy) {
            $base = $this->normalize((string) $taxonomy->url());

            if ($base !== '/' && $base === $path) {
                return ExclusionSubject::forTaxonomyIndex($taxonomy->handle(), $url);
            }
        }

        return new ExclusionSubject($url);
    }

    private function absolute(string $url): string
    {
        if (preg_match('#^https?://#i', $url) === 1) {
            return $url;
        }

        return url('/' . ltrim($url, '/'));
    }

    private function normalize(string $path): string
    {
        $trimmed = trim($path, '/');

        return $trimmed === '' ? '/' : '/' . $trimmed;
    }
}
