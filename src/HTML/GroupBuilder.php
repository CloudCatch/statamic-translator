<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\HTML;

use CloudCatch\StatamicTranslator\Support\TextNormalizer;

/**
 * Collects the pieces of one sentence as the document is walked.
 *
 * Text nodes and the inline elements between them arrive one token at a time;
 * this holds them until the sentence ends at a block boundary and then hands
 * back a single translatable string plus the map needed to put the translation
 * back into the same text nodes it came from.
 *
 * An inline element that wraps the whole sentence -- the `<a>` of a menu item,
 * the `<strong>` a heading was bolded with -- is not part of the sentence and
 * is peeled off before the string is returned. `<li><a>About</a></li>` and
 * `<li>About</li>` are the same word to a translator, so they share one row
 * of translation memory; it is also how Weglot segments, which is what makes
 * an imported Weglot memory line up with the live page.
 */
final class GroupBuilder
{
    /**
     * What has arrived so far, in document order.
     *
     * @var array<int, array{kind:'text', raw:string, ordinal:int}|array{kind:'open'|'close'|'void', tag:string}>
     */
    private array $events = [];

    /**
     * Markers opened and not yet closed, so a closer knows whether it has a partner.
     *
     * @var string[]
     */
    private array $open = [];

    /**
     * Collect the normalizer used to judge a finished sentence.
     *
     * @param  TextNormalizer  $normalizer  Decides whether a string is worth translating.
     */
    public function __construct(private readonly TextNormalizer $normalizer) {}

    /**
     * Whether anything has been collected.
     */
    public function isEmpty(): bool
    {
        foreach ($this->events as $event) {
            if ($event['kind'] === 'text') {
                return false;
            }
        }

        return true;
    }

    /**
     * Add a text node.
     *
     * @param  string  $raw  Text exactly as it appears in the document.
     * @param  int  $ordinal  Position of this text node among all text nodes.
     */
    public function text(string $raw, int $ordinal): void
    {
        $this->events[] = [
            'kind' => 'text',
            'raw' => $raw,
            'ordinal' => $ordinal,
        ];
    }

    /**
     * Add the opening of an inline element.
     *
     * @param  string  $tag  Upper-case tag name.
     */
    public function open(string $tag): void
    {
        $this->events[] = [
            'kind' => 'open',
            'tag' => $tag,
        ];
        $this->open[] = $tag;
    }

    /**
     * Add the closing of an inline element.
     *
     * @param  string  $tag  Upper-case tag name.
     */
    public function close(string $tag): void
    {
        // Ignore a closer for something never opened in this sentence: the sentence
        // began inside the element, so the marker would have no partner.
        if ($this->open === []) {
            return;
        }

        array_pop($this->open);

        $this->events[] = [
            'kind' => 'close',
            'tag' => $tag,
        ];
    }

    /**
     * Add an inline element that cannot contain anything, such as a line break.
     *
     * @param  string  $tag  Upper-case tag name.
     */
    public function void(string $tag): void
    {
        $this->events[] = [
            'kind' => 'void',
            'tag' => $tag,
        ];
    }

    /**
     * Close the sentence and return it, or null when there is nothing to translate.
     *
     * @return array{source:string, lead:string, trail:string, html:bool, slots:array<int, array{ordinal:int, region:int}>}|null
     */
    public function flush(): ?array
    {
        // A sentence is force-closed here -- most often by an excluded element
        // ending it -- while still holding an unclosed marker whenever the
        // excluded element sits inside one, such as a notranslate span nested
        // in a still-open <a>. Left alone, that marker reaches a provider with
        // no closer: not well-formed HTML, and nothing InlineMarkup::align()
        // can later match a translation against. Auto-closing whatever is
        // still open keeps this fragment well-formed; the element's own real
        // closing tag arrives later, once the excluded island has been
        // skipped, and simply starts a new sentence with nothing left open.
        while ($this->open !== []) {
            $this->events[] = [
                'kind' => 'close',
                'tag' => (string) array_pop($this->open),
            ];
        }

        $events = $this->unwrap($this->events);

        $this->reset();

        $plain = '';
        $markup = '';
        $has_markup = false;
        $slots = [];
        $region = 0;
        $marker = 0;

        foreach ($events as $event) {
            switch ($event['kind']) {
                case 'text':
                    $plain .= $event['raw'];
                    $markup .= InlineMarkup::encode($event['raw']);
                    $slots[] = [
                        'ordinal' => $event['ordinal'],
                        'region' => $region,
                    ];
                    break;

                case 'open':
                    $markup .= InlineMarkup::open($event['tag'], $marker);
                    $has_markup = true;
                    $marker++;
                    $region++;
                    break;

                case 'close':
                    $markup .= InlineMarkup::close($event['tag']);
                    $has_markup = true;
                    $region++;
                    break;

                case 'void':
                    $markup .= InlineMarkup::void($event['tag'], $marker);
                    $has_markup = true;
                    $marker++;
                    $region++;
                    break;
            }
        }

        if ($slots === [] || ! $this->normalizer->isTranslatable($plain)) {
            return null;
        }

        $buffer = $has_markup ? $markup : $plain;

        if (! preg_match('/^(\s*)(.*?)(\s*)$/su', $buffer, $matches)) {
            return null;
        }

        if ($matches[2] === '') {
            return null;
        }

        return [
            'source' => $matches[2],
            'lead' => $matches[1],
            'trail' => $matches[3],
            'html' => $has_markup,
            'slots' => $slots,
        ];
    }

    /**
     * Start a new sentence.
     */
    public function reset(): void
    {
        $this->events = [];
        $this->open = [];
    }

    /**
     * Peel off every inline element that wraps the whole sentence.
     *
     * The frame around a wrapper -- whitespace-only text nodes and empty
     * elements such as an icon's `<span></span>` -- is dropped first, since
     * none of it is anyone's to translate; a text node dropped here is not a
     * slot, so the document keeps it exactly as it was. Then, while the first
     * event opens an element and the last one closes that same element, both
     * go, and the frame is looked at again: `<a>\n<span>About</span>\n</a>` is
     * `About`.
     *
     * @param  array<int, array<string, mixed>>  $events  Events in document order.
     * @return array<int, array<string, mixed>>
     */
    private function unwrap(array $events): array
    {
        $before = -1;
        $after = count($events);

        while ($after > 0 && $after !== $before) {
            $before = $after;
            $events = $this->trimFrame($events);

            if (count($events) >= 2 && $events[0]['kind'] === 'open' && $this->closesAtEnd($events)) {
                array_shift($events);
                array_pop($events);
            }

            $after = count($events);
        }

        return $events;
    }

    /**
     * Drop whitespace-only text and empty elements from both ends of a sentence.
     *
     * @param  array<int, array<string, mixed>>  $events  Events in document order.
     * @return array<int, array<string, mixed>>
     */
    private function trimFrame(array $events): array
    {
        $events = array_values($events);

        while ($events !== []) {
            if ($this->isBlank($events[0])) {
                array_shift($events);

                continue;
            }

            if ($this->isEmptyPair($events, 0)) {
                array_splice($events, 0, 2);

                continue;
            }

            break;
        }

        while ($events !== []) {
            $last = count($events) - 1;

            if ($this->isBlank($events[$last])) {
                array_pop($events);

                continue;
            }

            if ($last >= 1 && $this->isEmptyPair($events, $last - 1)) {
                array_splice($events, $last - 1, 2);

                continue;
            }

            break;
        }

        return $events;
    }

    /**
     * Whether the first event opens an element that the last event closes.
     *
     * Depth must not return to zero before the end, or `<a>x</a> <a>y</a>` would
     * lose its first and last markers and keep a stray closer in the middle.
     *
     * @param  array<int, array<string, mixed>>  $events  Events starting with an opener.
     */
    private function closesAtEnd(array $events): bool
    {
        $last = count($events) - 1;

        if ($events[$last]['kind'] !== 'close' || $events[$last]['tag'] !== $events[0]['tag']) {
            return false;
        }

        $depth = 0;

        foreach ($events as $index => $event) {
            if ($event['kind'] === 'open') {
                $depth++;
            } elseif ($event['kind'] === 'close') {
                $depth--;
            }

            if ($depth === 0 && $index < $last) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether an event is a text node holding nothing but whitespace.
     *
     * @param  array<string, mixed>  $event  Event.
     */
    private function isBlank(array $event): bool
    {
        return $event['kind'] === 'text' && trim((string) $event['raw']) === '';
    }

    /**
     * Whether the events at an offset open and immediately close one element.
     *
     * @param  array<int, array<string, mixed>>  $events  Events.
     * @param  int  $at  Offset of the opener.
     */
    private function isEmptyPair(array $events, int $at): bool
    {
        return isset($events[$at + 1])
            && $events[$at]['kind'] === 'open'
            && $events[$at + 1]['kind'] === 'close'
            && $events[$at]['tag'] === $events[$at + 1]['tag'];
    }
}
