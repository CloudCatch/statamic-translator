<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\HTML;

/**
 * A small tokenizer for the inline-marker vocabulary.
 *
 * Marked-up sentences are short fragments such as
 * `Read our <a data-lt="0">pricing guide</a> today.` Reading them needs a
 * stream of tags and decoded text, not a document tree, so this walks the
 * string once and yields tokens. It is deliberately not a general HTML parser;
 * whole documents go through the DOM segmenter instead.
 *
 * Token shapes:
 *
 *   ['type' => 'text', 'text' => decoded text]
 *   ['type' => 'tag', 'name' => lower-case name, 'closing' => bool, 'attributes' => array<string,string>]
 */
final class HtmlTokenizer
{
    private const TAG = '~<(/?)([A-Za-z][A-Za-z0-9:-]*)((?:\s+[^\s=>/]+(?:\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+))?)*)\s*/?>~';

    /**
     * @return array<int, array<string, mixed>>
     */
    public static function tokenize(string $markup): array
    {
        $tokens = [];
        $offset = 0;

        if (preg_match_all(self::TAG, $markup, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return [['type' => 'text', 'text' => InlineMarkup::decode($markup)]];
        }

        foreach ($matches as $match) {
            $start = $match[0][1];

            if ($start > $offset) {
                $tokens[] = ['type' => 'text', 'text' => InlineMarkup::decode(substr($markup, $offset, $start - $offset))];
            }

            $tokens[] = [
                'type'       => 'tag',
                'name'       => strtolower($match[2][0]),
                'closing'    => $match[1][0] === '/',
                'attributes' => self::attributes($match[3][0]),
            ];

            $offset = $start + strlen($match[0][0]);
        }

        if ($offset < strlen($markup)) {
            $tokens[] = ['type' => 'text', 'text' => InlineMarkup::decode(substr($markup, $offset))];
        }

        return $tokens;
    }

    /**
     * @return array<string, string>
     */
    private static function attributes(string $source): array
    {
        $attributes = [];

        if (preg_match_all('~([^\s=>/]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s>]+)))?~', $source, $found, PREG_SET_ORDER)) {
            foreach ($found as $attribute) {
                $value = $attribute[2] ?? '';
                $value = $value !== '' ? $value : ($attribute[3] ?? '');
                $value = $value !== '' ? $value : ($attribute[4] ?? '');

                $attributes[strtolower($attribute[1])] = InlineMarkup::decode($value);
            }
        }

        return $attributes;
    }
}
