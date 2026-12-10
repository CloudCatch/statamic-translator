<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\HTML;

/**
 * A byte-preserving HTML token walker with in-place edits.
 *
 * Translating a page must change the words and nothing else. Parsing into a
 * DOM and serialising it back would normalise attribute quoting, drop
 * whitespace and reorder nothing it should not, so the page a visitor gets would
 * differ from the one Statamic rendered. This walker instead reports tokens
 * with their byte offsets and records edits against them; everything it was
 * not asked to touch is copied through unchanged.
 *
 * It is a tokenizer, not a tree builder. Elements are matched by name, never
 * by structure, which is how the segmenter wants to read them.
 *
 * Elements whose content is not markup (script, style, textarea, title and a
 * few others) come back as one tag token whose modifiable text is the content.
 * No closing-tag token is emitted for them.
 */
final class HtmlProcessor
{
    public const TAG = '#tag';
    public const TEXT = '#text';
    public const COMMENT = '#comment';
    public const DOCTYPE = 'html';
    public const CDATA = '#cdata-section';

    /** Elements whose content is character data, not markup. */
    private const RAW = ['SCRIPT', 'STYLE', 'TEXTAREA', 'TITLE', 'IFRAME', 'XMP', 'NOEMBED', 'NOFRAMES', 'PLAINTEXT'];

    /** Raw elements whose content still holds character references. */
    private const ESCAPABLE_RAW = ['TEXTAREA', 'TITLE'];

    private int $length;
    private int $cursor = 0;

    private ?string $type = null;
    private string $tagName = '';
    private bool $closer = false;
    private bool $selfClosing = false;

    /** @var array<string, array{name:string, start:int, end:int, valueStart:int, valueEnd:int, quote:string, hasValue:bool}> */
    private array $attributes = [];

    private int $tokenStart = 0;
    private int $attributeInsertAt = 0;
    private int $tokenEnd = 0;
    private int $textStart = 0;
    private int $textEnd = 0;

    /** @var array<int, array{0:int,1:int,2:string}> start, end, replacement */
    private array $edits = [];

    public function __construct(private readonly string $html)
    {
        $this->length = strlen($html);
    }

    public function nextToken(): bool
    {
        $this->resetToken();

        if ($this->cursor >= $this->length) {
            return false;
        }

        $html = $this->html;
        $at   = $this->cursor;

        if ($html[$at] !== '<') {
            $next = strpos($html, '<', $at);

            return $this->text($at, $next === false ? $this->length : $next);
        }

        $following = $html[$at + 1] ?? '';

        if ($following === '!') {
            return $this->markupDeclaration($at);
        }

        if ($following === '?') {
            return $this->bogusComment($at, $at + 2);
        }

        if ($following === '/') {
            $letter = $html[$at + 2] ?? '';

            if (ctype_alpha($letter)) {
                return $this->readTag($at, true);
            }

            if ($letter === '>') {
                $this->cursor = $at + 3;

                return $this->nextToken();
            }

            if ($letter === '') {
                return $this->text($at, $this->length);
            }

            return $this->bogusComment($at, $at + 2);
        }

        if (ctype_alpha($following)) {
            return $this->readTag($at, false);
        }

        // A stray "<" is text.
        $next = strpos($html, '<', $at + 1);

        return $this->text($at, $next === false ? $this->length : $next);
    }

    /**
     * Advance to the next tag token, skipping text, comments and the like.
     *
     * @param string|null $name Only stop on this tag (case-insensitive), when given.
     */
    public function nextTag(?string $name = null): bool
    {
        while ($this->nextToken()) {
            if ($this->type !== self::TAG || $this->closer) {
                continue;
            }

            if ($name === null || strcasecmp($name, $this->tagName) === 0) {
                return true;
            }
        }

        return false;
    }

    public function tokenType(): ?string
    {
        return $this->type;
    }

    /** Upper-case tag name of the current tag token. */
    public function tag(): string
    {
        return $this->tagName;
    }

    public function isTagCloser(): bool
    {
        return $this->type === self::TAG && $this->closer;
    }

    public function hasSelfClosingFlag(): bool
    {
        return $this->type === self::TAG && $this->selfClosing;
    }

    /**
     * @return string|true|null Decoded value, true for a bare attribute, null when absent.
     */
    public function attribute(string $name): string|bool|null
    {
        $attribute = $this->attributes[strtolower($name)] ?? null;

        if ($attribute === null) {
            return null;
        }

        if (! $attribute['hasValue']) {
            return true;
        }

        return html_entity_decode(
            substr($this->html, $attribute['valueStart'], $attribute['valueEnd'] - $attribute['valueStart']),
            ENT_QUOTES | ENT_HTML5,
            'UTF-8'
        );
    }

    /**
     * @return string[] Lower-case names of attributes starting with the prefix.
     */
    public function attributeNamesWithPrefix(string $prefix): array
    {
        $prefix = strtolower($prefix);

        return array_values(array_filter(
            array_keys($this->attributes),
            static fn (string $name): bool => str_starts_with($name, $prefix)
        ));
    }

    /**
     * Decoded text of a text token, or the content of a raw-text element.
     */
    public function modifiableText(): string
    {
        if ($this->type === self::COMMENT || $this->type === self::CDATA || $this->type === self::DOCTYPE) {
            return substr($this->html, $this->textStart, $this->textEnd - $this->textStart);
        }

        if ($this->type !== self::TEXT && ! ($this->type === self::TAG && ! $this->closer && in_array($this->tagName, self::RAW, true))) {
            return '';
        }

        $raw = substr($this->html, $this->textStart, $this->textEnd - $this->textStart);

        if ($this->type === self::TAG && ! in_array($this->tagName, self::ESCAPABLE_RAW, true)) {
            return $raw;
        }

        return html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Replace the current text token, or the content of a raw-text element.
     */
    public function setModifiableText(string $text): bool
    {
        if ($this->type === self::TEXT || ($this->type === self::TAG && in_array($this->tagName, self::ESCAPABLE_RAW, true))) {
            $this->edits[] = [$this->textStart, $this->textEnd, htmlspecialchars($text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8')];

            return true;
        }

        if ($this->type === self::TAG && in_array($this->tagName, self::RAW, true)) {
            $this->edits[] = [$this->textStart, $this->textEnd, $text];

            return true;
        }

        return false;
    }

    public function setAttribute(string $name, string $value): bool
    {
        if ($this->type !== self::TAG || $this->closer) {
            return false;
        }

        $attribute = $this->attributes[strtolower($name)] ?? null;

        if ($attribute === null) {
            return false;
        }

        $escaped = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        if ($attribute['hasValue'] && $attribute['quote'] !== '') {
            $this->edits[] = [$attribute['valueStart'], $attribute['valueEnd'], $escaped];
        } else {
            $this->edits[] = [$attribute['start'], $attribute['end'], sprintf('%s="%s"', $attribute['name'], $escaped)];
        }

        return true;
    }

    /**
     * Set an attribute on the current opening tag, adding it when the tag has none.
     */
    public function setOrAddAttribute(string $name, string $value): bool
    {
        if ($this->type !== self::TAG || $this->closer) {
            return false;
        }

        if (isset($this->attributes[strtolower($name)])) {
            return $this->setAttribute($name, $value);
        }

        $escaped       = htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $this->edits[] = [$this->attributeInsertAt, $this->attributeInsertAt, sprintf(' %s="%s"', $name, $escaped)];

        return true;
    }

    /**
     * Put markup immediately before the current token.
     */
    public function insertBefore(string $markup): void
    {
        $this->edits[] = [$this->tokenStart, $this->tokenStart, $markup];
    }

    /**
     * Put markup immediately after the current token.
     */
    public function insertAfter(string $markup): void
    {
        $this->edits[] = [$this->tokenEnd, $this->tokenEnd, $markup];
    }

    public function updatedHtml(): string
    {
        if ($this->edits === []) {
            return $this->html;
        }

        $edits = $this->edits;
        usort($edits, static fn (array $a, array $b): int => $a[0] <=> $b[0]);

        $out    = '';
        $offset = 0;

        foreach ($edits as [$start, $end, $replacement]) {
            if ($start < $offset) {
                continue;
            }

            $out   .= substr($this->html, $offset, $start - $offset) . $replacement;
            $offset = $end;
        }

        return $out . substr($this->html, $offset);
    }

    private function resetToken(): void
    {
        $this->type        = null;
        $this->tagName     = '';
        $this->closer      = false;
        $this->selfClosing = false;
        $this->attributes  = [];
    }

    private function text(int $start, int $end): bool
    {
        $this->type       = self::TEXT;
        $this->tokenStart = $this->textStart = $start;
        $this->tokenEnd   = $this->textEnd = $end;
        $this->cursor     = $end;

        return true;
    }

    private function markupDeclaration(int $at): bool
    {
        $html = $this->html;

        if (substr($html, $at, 4) === '<!--') {
            $close = strpos($html, '-->', $at + 4);
            $end   = $close === false ? $this->length : $close + 3;

            $this->type       = self::COMMENT;
            $this->tokenStart = $at;
            $this->textStart  = $at + 4;
            $this->textEnd    = $close === false ? $this->length : $close;
            $this->tokenEnd   = $end;
            $this->cursor     = $end;

            return true;
        }

        if (substr($html, $at, 9) === '<![CDATA[') {
            $close = strpos($html, ']]>', $at + 9);
            $end   = $close === false ? $this->length : $close + 3;

            $this->type       = self::CDATA;
            $this->tokenStart = $at;
            $this->textStart  = $at + 9;
            $this->textEnd    = $close === false ? $this->length : $close;
            $this->tokenEnd   = $end;
            $this->cursor     = $end;

            return true;
        }

        if (strncasecmp(substr($html, $at, 9), '<!DOCTYPE', 9) === 0) {
            $close = strpos($html, '>', $at + 9);
            $end   = $close === false ? $this->length : $close + 1;

            $this->type       = self::DOCTYPE;
            $this->tokenStart = $at;
            $this->textStart  = $at + 2;
            $this->textEnd    = $close === false ? $this->length : $close;
            $this->tokenEnd   = $end;
            $this->cursor     = $end;

            return true;
        }

        return $this->bogusComment($at, $at + 2);
    }

    private function bogusComment(int $at, int $contentStart): bool
    {
        $close = strpos($this->html, '>', $contentStart);
        $end   = $close === false ? $this->length : $close + 1;

        $this->type       = self::COMMENT;
        $this->tokenStart = $at;
        $this->textStart  = $contentStart;
        $this->textEnd    = $close === false ? $this->length : $close;
        $this->tokenEnd   = $end;
        $this->cursor     = $end;

        return true;
    }

    private function readTag(int $at, bool $closer): bool
    {
        $html = $this->html;
        $i    = $at + ($closer ? 2 : 1);
        $name = $i;

        while ($i < $this->length && ! ctype_space($html[$i]) && $html[$i] !== '/' && $html[$i] !== '>') {
            ++$i;
        }

        $tagName = strtoupper(substr($html, $name, $i - $name));

        // Attributes.
        $attributes  = [];
        $selfClosing = false;

        while ($i < $this->length) {
            while ($i < $this->length && (ctype_space($html[$i]) || $html[$i] === '/')) {
                if ($html[$i] === '/' && ($html[$i + 1] ?? '') === '>') {
                    $selfClosing = true;
                }

                ++$i;
            }

            if ($i >= $this->length || $html[$i] === '>') {
                break;
            }

            $attrStart = $i;

            // A leading "=" is part of the name, as in the HTML spec.
            ++$i;

            while ($i < $this->length && ! ctype_space($html[$i]) && $html[$i] !== '/' && $html[$i] !== '>' && $html[$i] !== '=') {
                ++$i;
            }

            $attrName = substr($html, $attrStart, $i - $attrStart);
            $end      = $i;
            $j        = $i;

            while ($j < $this->length && ctype_space($html[$j])) {
                ++$j;
            }

            $hasValue   = false;
            $quote      = '';
            $valueStart = $valueEnd = $end;

            if (($html[$j] ?? '') === '=') {
                ++$j;

                while ($j < $this->length && ctype_space($html[$j])) {
                    ++$j;
                }

                $hasValue = true;
                $first    = $html[$j] ?? '';

                if ($first === '"' || $first === "'") {
                    $quote      = $first;
                    $close      = strpos($html, $first, $j + 1);
                    $valueStart = $j + 1;
                    $valueEnd   = $close === false ? $this->length : $close;
                    $end        = $close === false ? $this->length : $close + 1;
                } else {
                    $valueStart = $j;

                    while ($j < $this->length && ! ctype_space($html[$j]) && $html[$j] !== '>') {
                        ++$j;
                    }

                    $valueEnd = $j;
                    $end      = $j;
                }

                $i = $end;
            }

            $key = strtolower($attrName);

            if (! isset($attributes[$key])) {
                $attributes[$key] = [
                    'name'       => $attrName,
                    'start'      => $attrStart,
                    'end'        => $end,
                    'valueStart' => $valueStart,
                    'valueEnd'   => $valueEnd,
                    'quote'      => $quote,
                    'hasValue'   => $hasValue,
                ];
            }
        }

        $close = $i < $this->length ? $i + 1 : $this->length;

        // New attributes go just before the closing ">", or before the "/" of a self-closing tag.
        $insertAt = $i < $this->length ? $i : $this->length;

        if ($selfClosing && $insertAt > 0 && $html[$insertAt - 1] === '/') {
            --$insertAt;
        }

        $this->attributeInsertAt = $insertAt;

        $this->type        = self::TAG;
        $this->tagName     = $tagName;
        $this->closer      = $closer;
        $this->selfClosing = $selfClosing && ! $closer;
        $this->attributes  = $closer ? [] : $attributes;
        $this->tokenStart  = $at;
        $this->tokenEnd    = $close;
        $this->cursor      = $close;

        if (! $closer && in_array($tagName, self::RAW, true)) {
            $this->consumeRawText($tagName, $close);
        }

        return true;
    }

    private function consumeRawText(string $tagName, int $from): void
    {
        $this->textStart = $from;

        if ($tagName === 'PLAINTEXT') {
            $this->textEnd = $this->tokenEnd = $this->cursor = $this->length;

            return;
        }

        if (preg_match('~</' . preg_quote($tagName, '~') . '(?=[\s/>])~i', $this->html, $match, PREG_OFFSET_CAPTURE, $from) !== 1) {
            $this->textEnd = $this->tokenEnd = $this->cursor = $this->length;

            return;
        }

        $this->textEnd = $match[0][1];
        $close         = strpos($this->html, '>', $this->textEnd);
        $this->cursor  = $this->tokenEnd = $close === false ? $this->length : $close + 1;
    }
}
