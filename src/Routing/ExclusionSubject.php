<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Routing;

/**
 * What a URL is, for an exclusion rule that needs more than the path.
 *
 * The same path is not enough to know that `/hats` is a product, so a rule
 * about a collection or a taxonomy is answered from this instead.
 */
final class ExclusionSubject
{
    public function __construct(
        public readonly string $url,
        public readonly ?string $collection = null,
        public readonly bool $isEntry = false,
        public readonly bool $isCollectionIndex = false,
        public readonly ?string $taxonomy = null,
        public readonly bool $isTerm = false,
        public readonly bool $isTaxonomyIndex = false,
        public readonly string $objectId = '',
        public readonly string $objectType = ''
    ) {
    }

    public static function forEntry(string $collection, string $url = '', string $objectId = ''): self
    {
        return new self($url, $collection, true, false, null, false, false, $objectId, $objectId === '' ? '' : 'entry');
    }

    public static function forTerm(string $taxonomy, string $url = '', string $objectId = ''): self
    {
        return new self($url, null, false, false, $taxonomy, true, false, $objectId, $objectId === '' ? '' : 'term');
    }

    public static function forCollectionIndex(string $collection, string $url): self
    {
        return new self($url, $collection, false, true);
    }

    public static function forTaxonomyIndex(string $taxonomy, string $url): self
    {
        return new self($url, null, false, false, $taxonomy, false, true);
    }
}
