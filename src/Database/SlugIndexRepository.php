<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Database;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Translated URL slugs, indexed both ways.
 *
 * Forward: an entry's slug in a language, to build a translated address.
 * Reverse: a slug in a language, to find the source slug a request really means.
 * A slug is only unique among its siblings, so the reverse lookup is scoped by parent.
 */
final class SlugIndexRepository
{
    public const TYPE_ENTRY = 'entry';
    public const TYPE_TERM  = 'term';

    /** @var array<string, bool> */
    private array $anyMemo = [];

    public function put(string $objectType, string $objectId, string $locale, string $translatedSlug, string $sourceSlug = '', string $parentId = ''): void
    {
        $now = now();

        $updated = DB::table(Tables::slugs())
            ->where('object_type', $objectType)
            ->where('object_id', $objectId)
            ->where('locale', $locale)
            ->update([
                'translated_slug' => $translatedSlug,
                'source_slug'     => $sourceSlug,
                'parent_id'       => $parentId,
                'updated_at'      => $now,
            ]);

        if ($updated === 0) {
            DB::table(Tables::slugs())->insert([
                'object_type'     => $objectType,
                'object_id'       => $objectId,
                'locale'          => $locale,
                'translated_slug' => $translatedSlug,
                'source_slug'     => $sourceSlug,
                'parent_id'       => $parentId,
                'created_at'      => $now,
                'updated_at'      => $now,
            ]);
        }

        $this->bumpFlags();
    }

    /**
     * Remove an object's slugs, in one language or all of them.
     */
    public function forget(string $objectType, string $objectId, ?string $locale = null): void
    {
        $query = DB::table(Tables::slugs())->where('object_type', $objectType)->where('object_id', $objectId);

        if ($locale !== null) {
            $query->where('locale', $locale);
        }

        $query->delete();

        $this->bumpFlags();
    }

    /**
     * Record that an object's own slug changed, so the index describes the source it now has.
     */
    public function updateSource(string $objectType, string $objectId, string $sourceSlug, string $parentId): void
    {
        DB::table(Tables::slugs())
            ->where('object_type', $objectType)
            ->where('object_id', $objectId)
            ->update(['source_slug' => $sourceSlug, 'parent_id' => $parentId, 'updated_at' => now()]);
    }

    /**
     * The row whose translated slug a request segment is, within its parent.
     *
     * More than one object can share a translated slug when they have different parents;
     * the parent decides. Among objects with the same parent the lowest id wins, so the
     * answer never depends on the order a database happens to return rows in.
     */
    public function resolveSegment(string $locale, string $objectType, string $translatedSlug, string $parentId = ''): ?object
    {
        return DB::table(Tables::slugs())
            ->where('locale', $locale)
            ->where('object_type', $objectType)
            ->where('translated_slug', $translatedSlug)
            ->where('parent_id', $parentId)
            ->orderBy('id')
            ->first();
    }

    public function translatedFor(string $objectType, string $objectId, string $locale): ?string
    {
        $slug = DB::table(Tables::slugs())
            ->where('object_type', $objectType)
            ->where('object_id', $objectId)
            ->where('locale', $locale)
            ->value('translated_slug');

        return is_string($slug) && $slug !== '' ? $slug : null;
    }

    /**
     * Translated slugs for many objects in one read.
     *
     * @param string[] $objectIds
     * @return array<string, string> Object id => translated slug.
     */
    public function translatedForMany(string $objectType, array $objectIds, string $locale): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($objectIds)), 500) as $chunk) {
            $rows = DB::table(Tables::slugs())
                ->where('object_type', $objectType)
                ->where('locale', $locale)
                ->whereIn('object_id', $chunk)
                ->get(['object_id', 'translated_slug']);

            foreach ($rows as $row) {
                if ($row->translated_slug !== '') {
                    $found[(string) $row->object_id] = (string) $row->translated_slug;
                }
            }
        }

        return $found;
    }

    /**
     * @return array<string, string> Locale => translated slug.
     */
    public function localesFor(string $objectType, string $objectId): array
    {
        return DB::table(Tables::slugs())
            ->where('object_type', $objectType)
            ->where('object_id', $objectId)
            ->pluck('translated_slug', 'locale')
            ->map(fn ($slug): string => (string) $slug)
            ->all();
    }

    /**
     * Whether a translated slug is already taken among an object's siblings.
     */
    public function conflicts(string $objectType, string $locale, string $parentId, string $translatedSlug, string $exceptObjectId = ''): bool
    {
        return DB::table(Tables::slugs())
            ->where('object_type', $objectType)
            ->where('locale', $locale)
            ->where('parent_id', $parentId)
            ->where('translated_slug', $translatedSlug)
            ->when($exceptObjectId !== '', fn ($query) => $query->where('object_id', '!=', $exceptObjectId))
            ->exists();
    }

    public function truncate(): void
    {
        DB::table(Tables::slugs())->delete();

        $this->bumpFlags();
    }

    /**
     * Whether any object has a translated slug in a language.
     *
     * Asked for every link on a page, so the answer is cached: a site with no translated
     * slugs at all should not pay a lookup per link to find that out.
     */
    public function hasAny(string $locale, string $objectType): bool
    {
        $key = $locale . '|' . $objectType;

        if (isset($this->anyMemo[$key])) {
            return $this->anyMemo[$key];
        }

        return $this->anyMemo[$key] = (bool) Cache::remember(
            $this->flagKey($locale, $objectType),
            3600,
            fn (): bool => DB::table(Tables::slugs())->where('locale', $locale)->where('object_type', $objectType)->exists()
        );
    }

    private function flagKey(string $locale, string $objectType): string
    {
        return 'translator:slugs:any:' . $this->flagVersion() . ':' . $locale . ':' . $objectType;
    }

    private function flagVersion(): int
    {
        return (int) Cache::get('translator:slugs:flags', 1);
    }

    private function bumpFlags(): void
    {
        $this->anyMemo = [];

        Cache::forever('translator:slugs:flags', $this->flagVersion() + 1);
    }
}
