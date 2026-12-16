<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

/**
 * Keeps chosen terms out of the hands of a translation provider.
 *
 * Brand and product names are the usual case: a machine translator will happily
 * turn "Acme Cloud" into "Nube Acme". Each protected term is swapped for an
 * opaque token before the text is sent and restored afterwards, so the provider
 * translates around it and the term comes back spelled exactly as configured.
 */
final class TermProtector
{
    /**
     * Terms to protect, longest first so "Acme Cloud" wins over "Acme".
     *
     * @var string[]
     */
    private array $terms;

    /**
     * Normalize and order the configured terms.
     *
     * @param  string[]  $terms  Terms that must survive translation verbatim.
     */
    public function __construct(array $terms = [])
    {
        $terms = array_values(
            array_unique(
                array_filter(array_map(static fn ($term): string => trim((string) $term), $terms))
            )
        );

        usort($terms, static fn (string $a, string $b): int => strlen($b) <=> strlen($a));

        $this->terms = $terms;
    }

    /**
     * Whether any term is configured.
     */
    public function isActive(): bool
    {
        return $this->terms !== [];
    }

    /**
     * Replace every protected term with a token.
     *
     * @param  string  $text  Source text.
     */
    public function protect(string $text): string
    {
        if (! $this->isActive() || $text === '') {
            return $text;
        }

        foreach ($this->terms as $index => $term) {
            $pattern = '/'.$this->boundary($term, true).preg_quote($term, '/').$this->boundary($term, false).'/iu';

            $replaced = preg_replace($pattern, $this->token($index), $text);

            if (is_string($replaced)) {
                $text = $replaced;
            }
        }

        return $text;
    }

    /**
     * Put every protected term back, spelled as configured.
     *
     * @param  string  $text  Translated text.
     */
    public function restore(string $text): string
    {
        if (! $this->isActive() || $text === '') {
            return $text;
        }

        foreach ($this->terms as $index => $term) {
            // Providers occasionally change the case of a token but not its shape.
            $replaced = preg_replace('/'.preg_quote($this->token($index), '/').'/i', $term, $text);

            if (is_string($replaced)) {
                $text = $replaced;
            }
        }

        return $text;
    }

    /**
     * The placeholder standing in for a term.
     *
     * Underscores and capitals travel through translation engines intact, and the
     * shape is unlikely to occur in real page copy.
     *
     * @param  int  $index  Term index.
     */
    private function token(int $index): string
    {
        return '__LT'.$index.'__';
    }

    /**
     * Word boundary for a term, omitted when the term does not start or end with a word character.
     *
     * `\b` before "#hashtag" or after "Acme!" would never match.
     *
     * @param  string  $term  Protected term.
     * @param  bool  $leading  Whether this is the boundary before the term.
     */
    private function boundary(string $term, bool $leading): string
    {
        $edge = $leading ? substr($term, 0, 1) : substr($term, -1);

        return preg_match('/\w/u', $edge) === 1 ? '\b' : '';
    }
}
