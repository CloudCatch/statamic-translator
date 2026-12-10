<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Database;

use Illuminate\Support\Facades\DB;

/**
 * How each page is handled in each language.
 *
 * The default needs no row: a page is translated automatically. A row names another way:
 *
 * - `disabled`: not in this language. The pipeline answers 404 and leaves the page out of
 *   hreflang, the switcher and the language redirect.
 * - `source`: not translated. The page is reachable in the language but shows its source text.
 * - `custom`: written by hand. The language has its own Statamic localization of the entry, and
 *   that is what visitors get, untouched by the machine.
 */
final class PageModeRepository
{
    public const DISABLED = 'disabled';
    public const SOURCE   = 'source';
    public const CUSTOM   = 'custom';
    public const AUTO     = 'auto';

    public const MODES = [self::DISABLED, self::SOURCE, self::CUSTOM];

    /** @var array<string, array<string, string>>|null */
    private ?array $memo = null;

    /**
     * Whether any page has a mode of its own anywhere, so a site with none pays nothing to ask.
     */
    public function any(): bool
    {
        return $this->loaded() !== [];
    }

    /**
     * Whether any page is written by hand in any language. Asked about every link on a page, so
     * a site without one pays for nothing.
     */
    public function anyCustom(): bool
    {
        foreach ($this->loaded() as $locales) {
            if (in_array(self::CUSTOM, $locales, true)) {
                return true;
            }
        }

        return false;
    }

    public function anyDisabled(): bool
    {
        return $this->any();
    }

    /**
     * The mode a page has in a language: one of the MODES, or AUTO.
     */
    public function modeFor(string $objectType, string $objectId, string $locale): string
    {
        if ($objectId === '') {
            return self::AUTO;
        }

        return $this->loaded()[$objectType . '|' . $objectId][$locale] ?? self::AUTO;
    }

    /**
     * @return array<string, string> Language => mode, for the languages that have one.
     */
    public function modesFor(string $objectType, string $objectId): array
    {
        return $this->loaded()[$objectType . '|' . $objectId] ?? [];
    }

    public function isDisabled(string $objectType, string $objectId, string $locale): bool
    {
        if ($objectId === '') {
            return false;
        }

        return $this->modeFor($objectType, $objectId, $locale) === self::DISABLED;
    }

    /**
     * @return string[] Languages this page is switched off for.
     */
    public function disabledLocales(string $objectType, string $objectId): array
    {
        return array_keys(array_filter($this->modesFor($objectType, $objectId), fn (string $mode): bool => $mode === self::DISABLED));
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
        // Switching a page back on only undoes "disabled"; a hand-written or source page stays as it is.
        if (! $disabled && $this->modeFor($objectType, $objectId, $locale) !== self::DISABLED) {
            return;
        }

        $this->setMode($objectType, $objectId, $locale, $disabled ? self::DISABLED : self::AUTO);
    }

    public function setMode(string $objectType, string $objectId, string $locale, string $mode): void
    {
        $query = DB::table(Tables::pageModes())->where('object_type', $objectType)->where('object_id', $objectId)->where('locale', $locale);

        if (in_array($mode, self::MODES, true)) {
            if ($query->exists()) {
                $query->update(['mode' => $mode, 'updated_at' => now()]);
            } else {
                DB::table(Tables::pageModes())->insert([
                    'object_type' => $objectType, 'object_id' => $objectId, 'locale' => $locale,
                    'mode' => $mode, 'created_at' => now(), 'updated_at' => now(),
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
     * @return array<string, array<string, string>>
     */
    private function loaded(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }

        $memo = [];

        try {
            foreach (DB::table(Tables::pageModes())->get(['object_type', 'object_id', 'locale', 'mode']) as $row) {
                $memo[$row->object_type . '|' . $row->object_id][$row->locale] = (string) $row->mode;
            }
        } catch (\Throwable) {
            // No table yet, as before the migration has run: every page is available.
        }

        return $this->memo = $memo;
    }
}
