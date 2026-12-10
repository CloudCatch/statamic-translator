<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Database;

use Illuminate\Support\Facades\DB;

/**
 * Which pages do not exist in which languages.
 *
 * The default needs no row: a page is translated automatically. A row says "not in this
 * language", and the pipeline then answers 404 for it and leaves it out of hreflang, the
 * switcher and the language redirect.
 */
final class PageModeRepository
{
    public const DISABLED = 'disabled';

    /** @var array<string, array<string, bool>>|null */
    private ?array $memo = null;

    /**
     * Whether any page is switched off anywhere, so a site with none pays nothing to ask.
     */
    public function anyDisabled(): bool
    {
        return $this->loaded() !== [];
    }

    public function isDisabled(string $objectType, string $objectId, string $locale): bool
    {
        if ($objectId === '') {
            return false;
        }

        return $this->loaded()[$objectType . '|' . $objectId][$locale] ?? false;
    }

    /**
     * @return string[] Languages this page is switched off for.
     */
    public function disabledLocales(string $objectType, string $objectId): array
    {
        return array_keys($this->loaded()[$objectType . '|' . $objectId] ?? []);
    }

    /**
     * @param string[] $objectIds
     * @return array<string, string[]> Object id => languages it is switched off for.
     */
    public function disabledForMany(string $objectType, array $objectIds): array
    {
        $out = [];

        foreach (array_chunk(array_values(array_unique($objectIds)), 500) as $chunk) {
            $rows = DB::table(Tables::pageModes())
                ->where('object_type', $objectType)
                ->whereIn('object_id', $chunk)
                ->where('mode', self::DISABLED)
                ->get(['object_id', 'locale']);

            foreach ($rows as $row) {
                $out[(string) $row->object_id][] = (string) $row->locale;
            }
        }

        return $out;
    }

    public function set(string $objectType, string $objectId, string $locale, bool $disabled): void
    {
        $query = DB::table(Tables::pageModes())->where('object_type', $objectType)->where('object_id', $objectId)->where('locale', $locale);

        if ($disabled) {
            if (! $query->exists()) {
                DB::table(Tables::pageModes())->insert([
                    'object_type' => $objectType, 'object_id' => $objectId, 'locale' => $locale,
                    'mode' => self::DISABLED, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        } else {
            $query->delete();
        }

        $this->memo = null;
    }

    public function forget(string $objectType, string $objectId): void
    {
        DB::table(Tables::pageModes())->where('object_type', $objectType)->where('object_id', $objectId)->delete();

        $this->memo = null;
    }

    /**
     * Every row, once per request. A site switches a handful of pages off, so this is small, and it
     * is asked about every link on every page.
     *
     * @return array<string, array<string, bool>>
     */
    private function loaded(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }

        $memo = [];

        try {
            foreach (DB::table(Tables::pageModes())->where('mode', self::DISABLED)->get(['object_type', 'object_id', 'locale']) as $row) {
                $memo[$row->object_type . '|' . $row->object_id][$row->locale] = true;
            }
        } catch (\Throwable) {
            // No table yet, as before the migration has run: every page is available.
        }

        return $this->memo = $memo;
    }
}
