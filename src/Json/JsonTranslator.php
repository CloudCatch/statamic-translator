<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Json;

use CloudCatch\StatamicTranslator\HTML\LinkRewriter;
use CloudCatch\StatamicTranslator\Translation\TranslationService;
use stdClass;

/**
 * Translates the readable strings inside a JSON payload and leaves the rest exactly as found.
 *
 * The walk happens twice on purpose. The first pass only collects strings, so the whole payload
 * costs one memory lookup and at most one provider request rather than one per value; the second
 * pass writes the answers back. Anything that cannot be parsed is returned as it arrived: a payload
 * is somebody else's contract, and a half-rewritten one is worse than an untranslated one.
 */
final class JsonTranslator
{
    private const MAX_DEPTH = 24;

    public function __construct(
        private readonly TranslationService $service,
        private readonly LinkRewriter $links,
        private readonly JsonRules $rules
    ) {
    }

    /**
     * @return string Translated JSON, or the input unchanged if it did not parse or nothing changed.
     */
    public function translateDocument(string $json, string $locale): string
    {
        if (trim($json) === '') {
            return $json;
        }

        // Objects rather than arrays: an empty JSON object and an empty JSON array are the same PHP
        // array, and re-encoding would turn one into the other in somebody else's payload.
        $data = json_decode($json);

        if (json_last_error() !== JSON_ERROR_NONE || (! is_object($data) && ! is_array($data))) {
            return $json;
        }

        $translated = $this->translateData($data, $locale);

        if ($translated == $data) { // Loose on purpose: two object graphs holding the same values.
            return $json;
        }

        // JSON_HEX_TAG: a translated value containing `</script>` must never end an inline block early.
        $encoded = json_encode($translated, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);

        return is_string($encoded) ? $encoded : $json;
    }

    /**
     * @param mixed $data Decoded payload.
     * @return mixed
     */
    public function translateData($data, string $locale)
    {
        $strings = [];
        $html    = [];

        $this->collect($data, new JsonNode(), 0, $strings, $html);

        $map     = $strings !== [] ? $this->service->translateStrings(array_values($strings), $locale) : [];
        $htmlMap = [];

        foreach ($html as $fragment) {
            $out = $this->service->translateHtml($fragment, $locale);

            if ($out !== $fragment) {
                $htmlMap[$fragment] = $out;
            }
        }

        return $this->apply($data, new JsonNode(), 0, $map, $htmlMap, $locale);
    }

    /**
     * @param array<string, string> $strings
     * @param array<string, string> $html
     */
    private function collect(mixed $data, JsonNode $at, int $depth, array &$strings, array &$html): void
    {
        if ($depth > self::MAX_DEPTH) {
            return;
        }

        if (is_string($data)) {
            if (trim($data) === '') {
                return;
            }

            $rule = $at->classify($this->rules);

            if ($rule === JsonRules::TEXT) {
                $strings[$data] = $data;
            } elseif ($rule === JsonRules::HTML) {
                $html[$data] = $data;
            }

            return;
        }

        $types = $this->typesOf($data);

        foreach ($this->children($data) as $key => $child) {
            // The descent has to match apply() exactly, or a string collected under one name is looked up under another.
            $this->collect($child, $at->descend($key, $types), $depth + 1, $strings, $html);
        }
    }

    /**
     * @param array<string, string> $map
     * @param array<string, string> $htmlMap
     * @return mixed
     */
    private function apply(mixed $data, JsonNode $at, int $depth, array $map, array $htmlMap, string $locale): mixed
    {
        if ($depth > self::MAX_DEPTH) {
            return $data;
        }

        if (is_string($data)) {
            return match ($at->classify($this->rules)) {
                JsonRules::URL  => $this->links->translateUrl($data, $locale),
                JsonRules::HTML => $htmlMap[$data] ?? $data,
                JsonRules::TEXT => $map[$data] ?? $data,
                default         => $data,
            };
        }

        if (is_object($data)) {
            $out   = new stdClass();
            $types = $this->typesOf($data);

            foreach (get_object_vars($data) as $key => $child) {
                $out->{$key} = $this->apply($child, $at->descend((string) $key, $types), $depth + 1, $map, $htmlMap, $locale);
            }

            return $out;
        }

        if (is_array($data)) {
            $out   = [];
            $types = $this->typesOf($data);

            foreach ($data as $key => $child) {
                $out[$key] = $this->apply($child, $at->descend($key, $types), $depth + 1, $map, $htmlMap, $locale);
            }

            return $out;
        }

        return $data;
    }

    /**
     * The schema.org `@type` of an object, lower-cased, as a list.
     *
     * @return string[]
     */
    private function typesOf(mixed $data): array
    {
        $type = $this->children($data)['@type'] ?? null;

        if (is_string($type)) {
            return [strtolower($type)];
        }

        if (! is_array($type)) {
            return [];
        }

        return array_map('strtolower', array_filter($type, 'is_string'));
    }

    /**
     * @return array<string|int, mixed>
     */
    private function children(mixed $data): array
    {
        if (is_object($data)) {
            return get_object_vars($data);
        }

        return is_array($data) ? $data : [];
    }
}
