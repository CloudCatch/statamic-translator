<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Multisite;

use CloudCatch\StatamicTranslator\Translation\TranslationService;
use Statamic\Contracts\Entries\Entry;
use Statamic\Fields\Field;
use Statamic\Fields\Fields;

/**
 * Starts a hand-written page from the one it is a version of, and translates it on request.
 *
 * Both steps leave the result as an ordinary Statamic localization that an editor owns from then on:
 * copying fills in every field so there is something to translate in place, and translating replaces
 * the words in the fields that hold prose. Nothing is ever translated behind an editor's back.
 */
final class EntryTranslator
{
    /** Fieldtypes whose value is a plain string of prose. */
    private const TEXT = ['text', 'textarea', 'markdown'];

    /** Fieldtypes that are a list of plain strings. */
    private const LIST = ['list'];

    /** Fieldtypes that hold other fields. */
    private const NESTED = ['group', 'grid', 'replicator', 'bard'];

    public function __construct(
        private readonly LocalizedSites $sites,
        private readonly TranslationService $translator
    ) {
    }

    /**
     * The localization of an entry in a site, made from its content when it does not exist yet.
     *
     * Made unpublished: copying a page is the start of writing it, and a visitor reading that language
     * keeps getting the automatic translation until the editor publishes the copy.
     */
    public function copy(Entry $entry, string $siteHandle, ?string $userId = null): Entry
    {
        $root     = $entry->root();

        // A structured collection keeps a tree per site, and a site added after the collection was made has none yet.
        $structure = $root->collection()->hasStructure() ? $root->collection()->structure() : null;

        if ($structure !== null && ! $structure->existsIn($siteHandle)) {
            $structure->makeTree($siteHandle)->save();
        }

        $existing = $root->in($siteHandle);

        if ($existing !== null) {
            return $existing;
        }

        $localized = $root->makeLocalization($siteHandle);
        $localized->published(false);
        $localized->data($root->data()->all());
        $localized->save();

        return $localized;
    }

    /**
     * Translate the prose fields of a localization from its origin, in place.
     *
     * @return array{fields:int, strings:int} What was translated.
     */
    public function translate(Entry $localization, string $locale): array
    {
        $origin = $localization->origin() ?? $localization->root();

        if ($origin === null || $origin->id() === $localization->id()) {
            return ['fields' => 0, 'strings' => 0];
        }

        $source = $origin->values()->all();
        $source['title'] = $origin->get('title');

        $fields = $localization->blueprint()->fields();

        // Every string in the entry travels in one request, so the page costs one provider call.
        $strings = [];
        $this->transform($source, $fields, static function (string $text) use (&$strings): string {
            $strings[$text] = $text;

            return $text;
        });

        $map = $this->translator->immediately(
            fn (): array => $this->translator->translateStrings(array_values($strings), $locale)
        );

        $changed = [];
        $result  = $this->transform($source, $fields, static fn (string $text): string => $map[$text] ?? $text, $changed);

        foreach ($result as $handle => $value) {
            if (! in_array($handle, $changed, true)) {
                continue;
            }

            $localization->set($handle, $value);
        }

        $localization->save();

        return ['fields' => count($changed), 'strings' => count($map)];
    }

    /**
     * Run a function over every string of prose in a set of values.
     *
     * @param array<string, mixed> $values
     * @param callable(string): string $apply
     * @param string[] $changed Handles whose value the function altered, at the top level.
     * @return array<string, mixed>
     */
    private function transform(array $values, Fields $fields, callable $apply, array &$changed = []): array
    {
        $out = $values;

        foreach ($fields->all() as $handle => $field) {
            if (! array_key_exists($handle, $values) || $values[$handle] === null || ! $this->translatable($field)) {
                continue;
            }

            $new = $this->value($values[$handle], $field, $apply);

            if ($new !== $values[$handle]) {
                $changed[] = $handle;
            }

            $out[$handle] = $new;
        }

        return $out;
    }

    /**
     * A field that is shared between languages is not for a localization to translate.
     */
    private function translatable(Field $field): bool
    {
        return $field->isLocalizable() || $field->handle() === 'title';
    }

    private function value(mixed $value, Field $field, callable $apply): mixed
    {
        $type = $field->type();

        if (in_array($type, self::TEXT, true)) {
            if (! is_string($value) || ($type === 'text' && ! in_array($field->get('input_type', 'text'), ['text', ''], true))) {
                return $value;
            }

            return $type === 'markdown' || $type === 'textarea' ? $this->paragraphs($value, $apply) : $this->line($value, $apply);
        }

        if (in_array($type, self::LIST, true) && is_array($value)) {
            return array_map(fn ($item) => is_string($item) ? $this->line($item, $apply) : $item, $value);
        }

        return match ($type) {
            'group'      => is_array($value) ? $this->transform($value, $field->fieldtype()->fields(), $apply) : $value,
            'grid'       => is_array($value) ? array_map(fn ($row) => is_array($row) ? $this->transform($row, $field->fieldtype()->fields(), $apply) : $row, $value) : $value,
            'replicator' => is_array($value) ? $this->sets($value, $field, $apply) : $value,
            'bard'       => is_array($value) ? $this->bard($value, $field, $apply) : $value,
            default      => $value,
        };
    }

    private function line(string $text, callable $apply): string
    {
        return trim($text) === '' ? $text : $this->keepSpace($text, $apply);
    }

    /**
     * Paragraph by paragraph, so a long text is many small things to translate and the same sentence
     * in two pages is one thing to pay for. Code fences are left alone.
     */
    private function paragraphs(string $text, callable $apply): string
    {
        $parts = preg_split('/(\R{2,})/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        if (! is_array($parts)) {
            return $text;
        }

        $inFence = false;

        foreach ($parts as $i => $part) {
            if ($i % 2 === 1 || trim($part) === '') {
                continue;
            }

            if (substr_count($part, '```') % 2 === 1) {
                $inFence = ! $inFence;
                continue;
            }

            if ($inFence || str_starts_with(ltrim($part, "\n"), '```') || preg_match('/^( {4}|\t)/', $part) === 1) {
                continue;
            }

            $parts[$i] = $this->keepSpace($part, $apply);
        }

        return implode('', $parts);
    }

    private function keepSpace(string $text, callable $apply): string
    {
        if (preg_match('/^(\s*)(.*?)(\s*)$/us', $text, $m) !== 1 || $m[2] === '') {
            return $text;
        }

        return $m[1] . $apply($m[2]) . $m[3];
    }

    /**
     * @param array<int, array<string, mixed>> $sets
     * @return array<int, array<string, mixed>>
     */
    private function sets(array $sets, Field $field, callable $apply): array
    {
        $config = $field->fieldtype()->flattenedSetsConfig();

        return array_map(function ($set) use ($config, $apply) {
            $handle = $set['type'] ?? null;

            if (! is_array($set) || $handle === null || ! isset($config[$handle]['fields'])) {
                return $set;
            }

            return $this->transform($set, new Fields($config[$handle]['fields']), $apply);
        }, $sets);
    }

    /**
     * A Bard document is a tree of nodes. The words are the text nodes; the nodes that are sets hold
     * values of their own, handled like any other nested fields.
     *
     * @param array<int, array<string, mixed>> $nodes
     * @return array<int, array<string, mixed>>
     */
    private function bard(array $nodes, Field $field, callable $apply): array
    {
        $config = $field->fieldtype()->flattenedSetsConfig();

        $walk = function (array $node) use (&$walk, $config, $apply): array {
            if (($node['type'] ?? '') === 'text' && isset($node['text']) && is_string($node['text'])) {
                $node['text'] = $this->line($node['text'], $apply);
            }

            if (($node['type'] ?? '') === 'set') {
                $values = $node['attrs']['values'] ?? null;
                $handle = $values['type'] ?? null;

                if (is_array($values) && $handle !== null && isset($config[$handle]['fields'])) {
                    $node['attrs']['values'] = $this->transform($values, new Fields($config[$handle]['fields']), $apply);
                }
            }

            if (isset($node['content']) && is_array($node['content'])) {
                $node['content'] = array_map($walk, $node['content']);
            }

            return $node;
        };

        return array_map($walk, $nodes);
    }
}
