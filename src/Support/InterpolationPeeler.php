<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

/**
 * Pulls runtime interpolations out of a segment so the leftover template can
 * share translation memory with every other filling of the same sentence.
 *
 * `"Test" has been added to your cart.` and `"Other" has been added to your cart.`
 * are different hashes. The skeleton `"%1$s" has been added to your cart.` is one
 * hash, and that is the unit that is safe to send to a provider: a developer
 * string, not the attacker-chosen coupon code or product name sitting in `%s`.
 *
 * A script's own substitution tokens are peeled the same way. `%s` / `%d`
 * are always tokens; anything else a plugin substitutes at runtime -- a
 * literal `###` a cart button fills with a quantity -- is named by that
 * plugin's integration through `translator_interpolation_tokens`, so it
 * never reaches a provider and is put back for the script to find.
 *
 * Conservative on purpose. A peel that cannot name the variable parts returns
 * nothing, and the caller treats the segment as an ordinary miss.
 */
final class InterpolationPeeler
{
    /**
     * Paired quotes whose interior is a runtime value.
     *
     * Apostrophes are deliberately absent: `don't` is English, not an interpolation.
     */
    private const QUOTES = '/"([^"]+)"|“([^”]+)”|&ldquo;(.+?)&rdquo;|&quot;(.+?)&quot;/iu';

    /**
     * Compiled template expressions, keyed by template.
     *
     * @var array<string, string|null>
     */
    private array $compiled = [];

    /**
     * Literal runtime tokens to isolate, longest first.
     *
     * @var string[]
     */
    private array $tokens;

    /**
     * Collect the literal tokens a page's scripts substitute at runtime.
     *
     * @param  string[]  $tokens  Literal tokens, such as `###`.
     */
    public function __construct(array $tokens = [])
    {
        $tokens = array_values(array_unique(array_filter(array_map('strval', $tokens))));
        usort($tokens, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $this->tokens = $tokens;
    }

    /**
     * Strip interpolations from a segment.
     *
     * Known sources are other strings already on this request (a product title
     * sitting in the same HTML) and are tried longest-first after quotes, so an
     * unquoted name can still become a placeholder. Templates are `sprintf`
     * strings gettext produced on this request, and a sentence that matches one
     * whole is that template filled in: the template is the skeleton and the
     * captured spans are the values, whether or not anything quoted them.
     *
     * @param  string  $text  Segment source.
     * @param  string[]  $known_sources  Other source strings from this request.
     * @param  string[]  $templates  Observed gettext strings carrying `%s` / `%d`.
     * @return array{skeleton:string, values:string[]}|null Skeleton and the peeled
     *                                                      values, or null when
     *                                                      nothing safe to peel.
     */
    public function peel(string $text, array $known_sources = [], array $templates = []): ?array
    {
        if ($text === '') {
            return null;
        }

        $values = [];
        $skeleton = $this->peelQuotes($text, $values);
        $skeleton = $this->peelKnown($skeleton, $known_sources, $values, $text);
        $skeleton = $this->peelTemplate($skeleton, $templates, $values);
        $skeleton = $this->peelLiteralTokens($skeleton, $values);
        $skeleton = $this->peelSprintfTokens($skeleton, $values);

        if ($values === [] || $skeleton === $text || ! $this->hasLetters($skeleton)) {
            return null;
        }

        return [
            'skeleton' => $skeleton,
            'values' => $values,
        ];
    }

    /**
     * Whether a translated skeleton still carries every placeholder.
     *
     * @param  string  $translated  Provider output, before values are restored.
     * @param  string[]  $values  Peeled values, in placeholder order.
     */
    public function survived(string $translated, array $values): bool
    {
        foreach (array_keys($values) as $index) {
            if (! str_contains($translated, $this->placeholder($index + 1))) {
                return false;
            }
        }

        return true;
    }

    /**
     * Put translated (or original) values back into a skeleton translation.
     *
     * @param  string  $translated  Skeleton translation carrying `%1$s` placeholders.
     * @param  string[]  $values  Values to restore, already in the target language
     *                            when a translation is known.
     * @return string|null The filled translation, or null when a placeholder vanished.
     */
    public function restore(string $translated, array $values): ?string
    {
        if (! $this->survived($translated, $values)) {
            return null;
        }

        foreach ($values as $index => $value) {
            $token = $this->placeholder($index + 1);
            $translated = str_replace($token, $value, $translated);
        }

        return $translated;
    }

    /**
     * Replace quoted spans with numbered placeholders, keeping the quote marks.
     *
     * Quotes that sit inside a tag (`data-lt="0"`, `href="/x"`) are attribute
     * syntax, not interpolations, and are left alone. So is a quoted span that
     * holds no letter or digit — `"—"` is punctuation, not a runtime value. A
     * numeric span is peeled: a coupon code like `"1231"` is exactly the kind of
     * runtime value that must not fuse to the surrounding template's hash.
     * Quote encodings are collapsed first (`&amp;quot;` → `&quot;`, `&#8220;` →
     * `“`) so Store API double-escaping and `wptexturize` share a skeleton
     * with the classic cart.
     *
     * @param  string  $text  Segment source.
     * @param  string[]  $values  Peeled values, appended in place.
     */
    private function peelQuotes(string $text, array &$values): string
    {
        $chunks = preg_split('/(<[^>]+>)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        if (! is_array($chunks)) {
            return $text;
        }

        $out = '';

        foreach ($chunks as $chunk) {
            if (isset($chunk[0]) && $chunk[0] === '<') {
                $out .= $chunk;

                continue;
            }

            $out .= $this->peelQuotesIn($chunk, $values);
        }

        return $out;
    }

    /**
     * Peel quotes in a stretch of text that is not inside a tag.
     *
     * @param  string  $text  Text chunk.
     * @param  string[]  $values  Peeled values, appended in place.
     */
    private function peelQuotesIn(string $text, array &$values): string
    {
        $text = $this->normalizeQuotes($text);

        $replaced = preg_replace_callback(
            self::QUOTES,
            function (array $found) use (&$values): string {
                $inner = $found[1] ?? '';
                if ($inner === '') {
                    $inner = $found[2] ?? '';
                }
                if ($inner === '') {
                    $inner = $found[3] ?? '';
                }
                if ($inner === '') {
                    $inner = $found[4] ?? '';
                }
                if ($inner === '' || preg_match('/[\p{L}\p{N}]/u', $inner) !== 1) {
                    return $found[0];
                }

                $values[] = $inner;

                return $this->wrap($found[0], $this->placeholder(count($values)));
            },
            $text
        );

        return is_string($replaced) ? $replaced : $text;
    }

    /**
     * Replace known source strings that still appear in the skeleton.
     *
     * @param  string  $skeleton  Text after quote peeling.
     * @param  string[]  $known_sources  Other source strings from this request.
     * @param  string[]  $values  Peeled values, appended in place.
     * @param  string  $original  The unpeeled segment, so we never replace it whole.
     */
    private function peelKnown(string $skeleton, array $known_sources, array &$values, string $original): string
    {
        $known_sources = array_values(
            array_unique(
                array_filter(
                    array_map(static fn ($source): string => (string) $source, $known_sources),
                    static fn (string $source): bool => $source !== ''
                        && $source !== $original
                        && strlen($source) < strlen($original)
                        && preg_match('/\p{L}/u', $source) === 1
                )
            )
        );

        usort($known_sources, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        foreach ($known_sources as $source) {
            // "Email address" sitting next to "Email address (optional)" is two
            // labels, not a title interpolated into a sentence. Peeling the
            // shorter one nests its translation inside the longer one's.
            $suffix = substr($original, strlen($source));
            if (str_starts_with($original, $source) && (bool) preg_match('/^\s*\([^)]*\)\s*$/u', $suffix)) {
                continue;
            }

            $pattern = '/'.$this->boundary($source, true).preg_quote($source, '/').$this->boundary($source, false).'/u';
            $token = $this->placeholder(count($values) + 1);
            $count = 0;
            $next = preg_replace($pattern, $token, $skeleton, -1, $count);

            if (is_string($next) && $count > 0) {
                $values[] = $source;
                $skeleton = $next;
            }
        }

        return $skeleton;
    }

    /**
     * Match the sentence against an observed gettext template, whole.
     *
     * `Billing First name is a required field.` against the observed
     * `%s is a required field.` yields the skeleton `%1$s is a required field.`
     * and the value `Billing First name`. The template is the developer's
     * string, so the skeleton is bounded however the value was chosen; the
     * value itself never goes anywhere.
     *
     * Tried after quotes and known sources, so a sentence those already peeled
     * keeps its skeleton, and a capture that would swallow one of their
     * placeholders is refused rather than nested. Longest template first, as
     * the caller orders them, so the most specific one wins.
     *
     * @param  string  $skeleton  Text after quote and known-source peeling.
     * @param  string[]  $templates  Observed templates, most specific first.
     * @param  string[]  $values  Peeled values, appended in place.
     */
    private function peelTemplate(string $skeleton, array $templates, array &$values): string
    {
        if ($templates === [] || $skeleton === '' || strlen($skeleton) > 2000) {
            return $skeleton;
        }

        foreach ($templates as $template) {
            $template = (string) $template;
            $pattern = $this->compile($template);

            if ($pattern === null || preg_match($pattern, $skeleton, $found) !== 1) {
                continue;
            }

            $captured = array_slice($found, 1);

            foreach ($captured as $value) {
                // A capture holding a placeholder means the template is wider than
                // what quotes already isolated; keep the narrower skeleton.
                if (trim($value) === '' || preg_match('/%\d+\$s/', $value) === 1) {
                    continue 2;
                }
            }

            $index = count($values);
            $next = preg_replace_callback(
                '/(?<!%)%(?:\d+\$)?[sd]/',
                function () use (&$index): string {
                    return $this->placeholder(++$index);
                },
                $template
            );

            if (! is_string($next)) {
                continue;
            }

            foreach ($captured as $value) {
                $values[] = $value;
            }

            return $next;
        }

        return $skeleton;
    }

    /**
     * A whole-string expression for a `sprintf` template, or null when it has
     * nothing to say.
     *
     * Each token becomes a lazy capture; everything between is literal. A
     * template with no letters outside its tokens -- an address format such as
     * `%s, %s` -- would match nearly anything and isolate nothing, so it is not
     * compiled at all.
     *
     * @param  string  $template  Observed gettext string.
     */
    private function compile(string $template): ?string
    {
        if (array_key_exists($template, $this->compiled)) {
            return $this->compiled[$template];
        }

        $pieces = preg_split('/(?<!%)%(?:\d+\$)?[sd]/', $template);

        if (! is_array($pieces) || count($pieces) < 2 || ! $this->hasLetters(implode(' ', $pieces))) {
            $this->compiled[$template] = null;

            return null;
        }

        $quoted = array_map(
            static fn (string $piece): string => preg_quote(str_replace('%%', '%', $piece), '/'),
            $pieces
        );

        $this->compiled[$template] = '/^'.implode('(.+?)', $quoted).'$/su';

        return $this->compiled[$template];
    }

    /**
     * Replace each configured literal token with a numbered placeholder.
     *
     * A cart button stores `### in cart` and substitutes the count in
     * JavaScript. Sending the hashes to a provider risks losing them; restoring
     * the same token keeps `replace("###", qty)` working. A token is matched
     * only where it stands alone: `####` is not `###`, so a run of the token's
     * own edge character on either side is not a match.
     *
     * @param  string  $skeleton  Text after quote and known-source peeling.
     * @param  string[]  $values  Peeled values, appended in place.
     */
    private function peelLiteralTokens(string $skeleton, array &$values): string
    {
        foreach ($this->tokens as $token) {
            if (! str_contains($skeleton, $token)) {
                continue;
            }

            $first = preg_quote(substr($token, 0, 1), '/');
            $last = preg_quote(substr($token, -1), '/');
            $pattern = '/(?<!'.$first.')'.preg_quote($token, '/').'(?!'.$last.')/';

            $replaced = preg_replace_callback(
                $pattern,
                function () use (&$values, $token): string {
                    $values[] = $token;

                    return $this->placeholder(count($values));
                },
                $skeleton
            );

            if (is_string($replaced)) {
                $skeleton = $replaced;
            }
        }

        return $skeleton;
    }

    /**
     * Replace unnumbered sprintf tokens (`%s`, `%d`) with numbered placeholders.
     *
     * Already-numbered `%1$s` is left alone: that is this class's own vocabulary,
     * or a price format, not a script's template token.
     *
     * @param  string  $skeleton  Text after other peels.
     * @param  string[]  $values  Peeled values, appended in place.
     */
    private function peelSprintfTokens(string $skeleton, array &$values): string
    {
        if (! str_contains($skeleton, '%s') && ! str_contains($skeleton, '%d')) {
            return $skeleton;
        }

        $replaced = preg_replace_callback(
            '/(?<!%)%[sd]/',
            function (array $found) use (&$values): string {
                $values[] = $found[0];

                return $this->placeholder(count($values));
            },
            $skeleton
        );

        return is_string($replaced) ? $replaced : $skeleton;
    }

    /**
     * Rebuild a quoted match with the same delimiters around a placeholder.
     *
     * @param  string  $quoted  The full quoted match, delimiters included.
     * @param  string  $placeholder  `%N$s`.
     */
    private function wrap(string $quoted, string $placeholder): string
    {
        if (str_starts_with($quoted, '"')) {
            return '"'.$placeholder.'"';
        }

        if (str_starts_with($quoted, '“')) {
            return '“'.$placeholder.'”';
        }

        if (preg_match('/^&ldquo;/i', $quoted) === 1) {
            return '&ldquo;'.$placeholder.'&rdquo;';
        }

        return '&quot;'.$placeholder.'&quot;';
    }

    /**
     * A numbered sprintf placeholder.
     *
     * @param  int  $index  1-based index.
     */
    private function placeholder(int $index): string
    {
        return '%'.$index.'$s';
    }

    /**
     * Collapse quote encodings onto the forms {@see self::QUOTES} already matches.
     *
     * Not a full entity decode: `&lt;` must stay `&lt;` so a text chunk cannot
     * grow fake tags after the tag split.
     *
     * @param  string  $text  Text that is not inside a tag.
     */
    private function normalizeQuotes(string $text): string
    {
        $text = str_ireplace('&amp;quot;', '&quot;', $text);
        $text = str_ireplace(
            ['&#8220;', '&#x201c;', '&#8221;', '&#x201d;'],
            ['“', '“', '”', '”'],
            $text
        );

        return str_ireplace(['&#34;', '&#x22;'], '"', $text);
    }

    /**
     * Whether the skeleton still holds letters after placeholders are ignored.
     *
     * A peel that leaves only `"%1$s"` has not isolated a template.
     *
     * @param  string  $skeleton  Peeled text.
     */
    private function hasLetters(string $skeleton): bool
    {
        $remainder = (string) preg_replace('/%\d+\$s/', '', $skeleton);

        return preg_match('/\p{L}/u', $remainder) === 1;
    }

    /**
     * Word boundary for a known source, omitted when the source does not start
     * or end with a word character.
     *
     * @param  string  $source  Known source string.
     * @param  bool  $leading  Whether this is the boundary before the source.
     */
    private function boundary(string $source, bool $leading): string
    {
        $edge = $leading ? substr($source, 0, 1) : substr($source, -1);

        return preg_match('/\w/u', $edge) === 1 ? '\b' : '';
    }
}
