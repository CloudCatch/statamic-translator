<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Language;

use Illuminate\Support\Str;
use CloudCatch\StatamicTranslator\Database\SlugIndexRepository;
use Statamic\Contracts\Entries\Entry;
use Statamic\Contracts\Taxonomies\Term;

/**
 * Keeps the translated-slug index honest.
 *
 * The index is the one place translated slugs live. This service is its one writer: it
 * cleans what a person typed, keeps it unique among siblings the way a duplicate slug is
 * suffixed anywhere else, and keeps the source side of each row in step when an entry is
 * renamed, moved or deleted.
 */
final class SlugService
{
    public function __construct(
        private readonly SlugIndexRepository $index,
        private readonly LanguageConfigRepository $config
    ) {
    }

    /**
     * Give an entry or term a slug in a language.
     *
     * @return string The slug actually stored, which may carry a suffix to stay unique.
     */
    public function set(Entry|Term $object, string $locale, string $slug): string
    {
        $type   = $this->typeOf($object);
        $id     = (string) $object->id();
        $parent = $this->parentOf($object);
        $slug   = self::clean($slug);

        // An empty slug is how a person says "use the source one".
        if ($slug === '' || $slug === (string) $object->slug()) {
            $this->index->forget($type, $id, $locale);

            return '';
        }

        $unique = $this->unique($type, $locale, $parent, $slug, $id);

        $this->index->put($type, $id, $locale, $unique, (string) $object->slug(), $parent);

        return $unique;
    }

    public function forget(Entry|Term $object, ?string $locale = null): void
    {
        $this->index->forget($this->typeOf($object), (string) $object->id(), $locale);
    }

    /**
     * The slug an object has in a language, or null when it uses its own.
     */
    public function get(Entry|Term $object, string $locale): ?string
    {
        return $this->index->translatedFor($this->typeOf($object), (string) $object->id(), $locale);
    }

    /**
     * An object was saved: describe its source slug and parent as they are now.
     */
    public function sync(Entry|Term $object): void
    {
        $this->index->updateSource($this->typeOf($object), (string) $object->id(), (string) $object->slug(), $this->parentOf($object));

        // A slug that now equals the source slug says nothing and only costs a row.
        foreach ($this->index->localesFor($this->typeOf($object), (string) $object->id()) as $locale => $slug) {
            if ($slug === (string) $object->slug()) {
                $this->index->forget($this->typeOf($object), (string) $object->id(), $locale);
            }
        }
    }

    /**
     * Drop the slugs of languages the site no longer serves.
     *
     * @return int Rows removed.
     */
    public function pruneUnservedLanguages(): int
    {
        $served  = $this->config->enabled();
        $removed = 0;

        foreach (['entry', 'term'] as $type) {
            foreach (\Illuminate\Support\Facades\DB::table(\CloudCatch\StatamicTranslator\Database\Tables::slugs())->where('object_type', $type)->get(['object_id', 'locale']) as $row) {
                if (! in_array($row->locale, $served, true)) {
                    $this->index->forget($type, (string) $row->object_id, (string) $row->locale);
                    ++$removed;
                }
            }
        }

        return $removed;
    }

    /**
     * What a person typed, made fit for an address.
     *
     * Letters from any alphabet are kept: `/es/café` and `/ja/会社概要` are real addresses.
     */
    public static function clean(string $slug): string
    {
        $slug = mb_strtolower(trim($slug));
        $slug = str_replace(['_', ' ', '/'], '-', $slug);
        $slug = preg_replace('/[^\p{L}\p{N}\-]+/u', '', $slug) ?? '';
        $slug = preg_replace('/-{2,}/', '-', $slug) ?? '';

        return mb_substr(trim($slug, '-'), 0, 190);
    }

    /**
     * Turn a title or phrase into a slug, transliterating nothing.
     */
    public static function fromText(string $text): string
    {
        return self::clean(Str::of($text)->lower()->replaceMatches('/[\s\p{P}]+/u', '-')->toString());
    }

    private function unique(string $type, string $locale, string $parent, string $slug, string $id): string
    {
        $candidate = $slug;
        $counter   = 2;

        while ($this->index->conflicts($type, $locale, $parent, $candidate, $id)) {
            $candidate = $slug . '-' . $counter++;
        }

        return $candidate;
    }

    private function typeOf(Entry|Term $object): string
    {
        return $object instanceof Term ? SlugIndexRepository::TYPE_TERM : SlugIndexRepository::TYPE_ENTRY;
    }

    private function parentOf(Entry|Term $object): string
    {
        if ($object instanceof Term) {
            return '';
        }

        return (string) ($object->parent()?->id() ?? '');
    }
}
