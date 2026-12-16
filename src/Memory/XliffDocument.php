<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Memory;

use CloudCatch\StatamicTranslator\Contracts\StreamingMemoryFormat;
use CloudCatch\StatamicTranslator\Dto\MemoryRecord;
use CloudCatch\StatamicTranslator\Dto\TranslationStatus;
use CloudCatch\StatamicTranslator\HTML\ElementRules;
use CloudCatch\StatamicTranslator\HTML\InlineMarkup;
use CloudCatch\StatamicTranslator\Support\Locales;
use CloudCatch\StatamicTranslator\Support\Text;
use CloudCatch\StatamicTranslator\Support\Xml;
use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DOMXPath;
use Generator;
use RuntimeException;
use XMLReader;

/**
 * XLIFF 1.2: the file a professional translator's CAT tool actually opens.
 *
 * 2.1 is the newer standard and almost nobody's toolchain reads it reliably.
 * 1.2 is what Trados, memoQ, Crowdin and every agency still ask for.
 *
 * Inline markers travel as `<g>` and `<x>` so the tool shows them as badges
 * rather than editable text. A translation that drops one is rejected on the
 * way back in, the same way a page render would refuse it.
 */
final class XliffDocument implements StreamingMemoryFormat
{
    private const NS = 'urn:oasis:names:tc:xliff:document:1.2';

    /**
     * Records collected between open and close, keyed by target locale.
     *
     * @var array<string, MemoryRecord[]>
     */
    private array $files = [];

    /**
     * Header written into each file's note.
     *
     * @var array<string, mixed>
     */
    private array $header = [];

    /**
     * Short name used in requests, commands and filenames.
     */
    public function id(): string
    {
        return 'xliff';
    }

    /**
     * Filename extension, without the dot.
     */
    public function extension(): string
    {
        return 'xliff';
    }

    /**
     * Content type to serve a download as.
     */
    public function contentType(): string
    {
        return 'application/x-xliff+xml';
    }

    /**
     * Remember the header; the document is written on close.
     *
     * @param  array<string, mixed>  $header  What the exporting site knows about this file.
     */
    public function open(array $header): string
    {
        $this->header = $header;
        $this->files = [];

        return '';
    }

    /**
     * Hold records until the document can be closed as well-formed XML.
     *
     * @param  MemoryRecord[]  $records  Records.
     */
    public function write(array $records): string
    {
        foreach ($records as $record) {
            $this->files[$record->locale][] = $record;
        }

        return '';
    }

    /**
     * The complete document.
     */
    public function close(): string
    {
        $default_source = (string) ($this->header['source_locale'] ?? 'en');
        $files = '';

        foreach ($this->files as $locale => $records) {
            $source = $records[0]->source_locale !== '' ? $records[0]->source_locale : $default_source;
            $units = '';

            foreach ($records as $record) {
                $units .= $this->unit($record);
            }

            $files .= sprintf(
                '  <file original="translator" source-language="%1$s" target-language="%2$s" datatype="html" date="%3$s">'."\n"
                .'    <body>'."\n"
                .'%4$s'
                .'    </body>'."\n"
                .'  </file>'."\n",
                Xml::escape(Locales::bcp47($source)),
                Xml::escape(Locales::bcp47($locale)),
                Xml::escape((string) ($this->header['generated_at'] ?? gmdate('c'))),
                $units
            );
        }

        $this->files = [];
        $this->header = [];

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<xliff version="1.2" xmlns="'.self::NS.'">'."\n"
            .$files
            .'</xliff>'."\n";
    }

    /**
     * Read an XLIFF document back into records.
     *
     * @param  string  $contents  File contents.
     * @return array{records: MemoryRecord[], header: array<string, mixed>, messages: string[], invalid: int}
     */
    public function parse(string $contents): array
    {
        $records = [];
        $messages = [];
        $invalid = 0;

        if (trim($contents) === '') {
            return [
                'records' => [],
                'header' => [],
                'messages' => [],
                'invalid' => 0,
            ];
        }

        $previous = libxml_use_internal_errors(true);
        $document = new DOMDocument;

        // LIBXML_NONET stops the parser reaching the network for anything the
        // document points at, and PHP does not substitute entities unless asked
        // with LIBXML_NOENT, which is why the classic file-read XXE does not
        // work here. Neither of those is a reason to accept a DTD: the cost of a
        // document that declares one is paid during the parse, before there is
        // anything to inspect, and an XLIFF file has no use for one anyway.
        $loaded = ! $this->declaresDoctype($contents)
            && $document->loadXML($contents, LIBXML_NONET);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return [
                'records' => [],
                'header' => [],
                'messages' => [Text::t('The XLIFF file is not well-formed XML and could not be read.')],
                'invalid' => 1,
            ];
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('xlf', self::NS);

        $files = $xpath->query('//xlf:file');
        if ($files === false || $files->length === 0) {
            $files = $xpath->query('//file');
        }

        if ($files === false) {
            return [
                'records' => [],
                'header' => [],
                'messages' => [],
                'invalid' => 0,
            ];
        }

        foreach ($files as $file) {
            if (! $file instanceof DOMElement) {
                continue;
            }

            $source_locale = Locales::normalize($file->getAttribute('source-language'));
            $locale = Locales::normalize($file->getAttribute('target-language'));

            $units = $xpath->query('.//xlf:trans-unit', $file);
            if ($units === false || $units->length === 0) {
                $units = $xpath->query('.//trans-unit', $file);
            }

            if ($units === false) {
                continue;
            }

            foreach ($units as $unit) {
                if (! $unit instanceof DOMElement) {
                    continue;
                }

                $record = $this->recordFromUnit($unit, $source_locale, $locale);

                if ($record === null) {
                    $invalid++;
                    $unit_id = $unit->getAttribute('id');
                    $messages[] = sprintf(
                        /* translators: %s: trans-unit id. */
                        Text::t('Translation unit %s is missing a source string or a language, and was skipped.'),
                        $unit_id !== '' ? $unit_id : '?'
                    );

                    continue;
                }

                $records[] = $record;
            }
        }

        return [
            'records' => $records,
            'header' => [],
            'messages' => $messages,
            'invalid' => $invalid,
        ];
    }

    /**
     * Walk a document's trans-units in order without holding the tree.
     *
     * XMLReader is a pull parser: it keeps one node in memory at a time, so a
     * file of any size costs the same to read. Each `<trans-unit>` is expanded
     * into a small DOM fragment on its own and handed to the same code the
     * whole-document parse uses, so the two paths cannot disagree about what a
     * unit means.
     *
     * @param  string  $path  Readable local path.
     * @param  int  $skip  Records already consumed.
     * @return Generator<int, MemoryRecord|string>
     *
     * @throws RuntimeException When the file is not readable or not well-formed.
     */
    public function stream(string $path, int $skip = 0): Generator
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Local temporary file the importer owns; prolog only.
        $prolog = file_get_contents($path, false, null, 0, 4096);

        if ($prolog === false) {
            throw new RuntimeException(Text::t('The uploaded file could not be read.'));
        }

        if (trim($prolog) === '') {
            return;
        }

        // Same refusal as parse(), for the same reason: an XLIFF file has no
        // use for a DTD, and the cost of one is paid before anything can be
        // inspected.
        if ($this->declaresDoctype($prolog)) {
            throw new RuntimeException(Text::t('The XLIFF file is not well-formed XML and could not be read.'));
        }

        $previous = libxml_use_internal_errors(true);
        $reader = new XMLReader;

        try {
            if (! $reader->open($path, null, LIBXML_NONET)) {
                throw new RuntimeException(Text::t('The XLIFF file is not well-formed XML and could not be read.'));
            }

            $reader->setParserProperty(XMLReader::LOADDTD, false);
            $reader->setParserProperty(XMLReader::SUBST_ENTITIES, false);
            $reader->setParserProperty(XMLReader::VALIDATE, false);

            $source_locale = '';
            $locale = '';
            $ordinal = 0;
            $ok = $reader->read();

            while ($ok) {
                if ($reader->nodeType !== XMLReader::ELEMENT) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.
                    $ok = $reader->read();

                    continue;
                }

                $name = $reader->localName; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- XMLReader API.

                if ($name === 'file') {
                    $source_locale = Locales::normalize((string) $reader->getAttribute('source-language'));
                    $locale = Locales::normalize((string) $reader->getAttribute('target-language'));
                    $ok = $reader->read();

                    continue;
                }

                if ($name !== 'trans-unit') {
                    $ok = $reader->read();

                    continue;
                }

                $ordinal++;

                if ($ordinal <= $skip) {
                    // next() steps over the subtree without building it.
                    $ok = $reader->next();

                    continue;
                }

                // A fresh document per unit, so nothing accumulates between them.
                // Silenced because a file cut off inside a unit makes expand()
                // warn as well as return false, and the false is what matters.
                // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
                $unit = @$reader->expand(new DOMDocument);

                if (! $unit instanceof DOMElement) {
                    throw new RuntimeException(Text::t('The XLIFF file is not well-formed XML and could not be read.'));
                }

                $record = $this->recordFromUnit($unit, $source_locale, $locale);

                if ($record === null) {
                    $unit_id = $unit->getAttribute('id');

                    yield sprintf(
                        /* translators: %s: trans-unit id. */
                        Text::t('Translation unit %s is missing a source string or a language, and was skipped.'),
                        $unit_id !== '' ? $unit_id : '?'
                    );
                } else {
                    yield $record;
                }

                $ok = $reader->next();
            }

            foreach (libxml_get_errors() as $error) {
                if ($error->level === LIBXML_ERR_FATAL) {
                    throw new RuntimeException(Text::t('The XLIFF file is not well-formed XML and could not be read.'));
                }
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * Roughly how many records a block holds: one per `<trans-unit` start tag.
     *
     * The tag may be split across two blocks, so the tail of each block is
     * carried into the next and only matches that reach into the new bytes are
     * counted -- anything wholly inside the carried tail was counted already.
     *
     * @param  string  $block  Next block of bytes.
     * @param  string  $carry  Tail carried from the previous call; updated in place.
     */
    public function countHint(string $block, string &$carry): int
    {
        $token_length = strlen('<trans-unit') + 1;
        $data = $carry.$block;
        $boundary = strlen($carry);
        $count = 0;

        if (preg_match_all('/<trans-unit[\s\/>]/', $data, $matches, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($matches[0] as $match) {
                if ((int) $match[1] + strlen((string) $match[0]) > $boundary) {
                    $count++;
                }
            }
        }

        $carry = (string) substr($data, -($token_length - 1));

        return $count;
    }

    /**
     * One trans-unit.
     *
     * @param  MemoryRecord  $record  Record.
     */
    private function unit(MemoryRecord $record): string
    {
        $state = $this->state($record);
        $note = $this->note($record);
        $hash = Xml::escape($record->source_hash);
        $src = $this->inlineToXliff($record->source_text);

        $effective = $record->effective();
        $target = $effective === null ? '' : $this->inlineToXliff($effective);

        $alt = '';
        if ($record->manual !== null && $record->automatic !== null) {
            $alt = sprintf(
                '        <alt-trans origin="%s"><target>%s</target></alt-trans>'."\n",
                Xml::escape($record->provider !== '' ? $record->provider : 'automatic'),
                $this->inlineToXliff($record->automatic)
            );
        }

        return sprintf(
            '      <trans-unit id="%1$s" resname="%1$s" xml:space="preserve">'."\n"
            .'        <source>%2$s</source>'."\n"
            .'        <target state="%3$s">%4$s</target>'."\n"
            .'%5$s'
            .'        <note>%6$s</note>'."\n"
            .'      </trans-unit>'."\n",
            $hash,
            $src,
            Xml::escape($state),
            $target,
            $alt,
            Xml::escape($note)
        );
    }

    /**
     * XLIFF state for a record.
     *
     * @param  MemoryRecord  $record  Record.
     */
    private function state(MemoryRecord $record): string
    {
        return match ($record->status) {
            TranslationStatus::Pending => 'needs-translation',
            TranslationStatus::Failed => 'needs-translation',
            TranslationStatus::Stale => 'needs-review-translation',
            TranslationStatus::Manual => $record->is_locked ? 'final' : 'translated',
            TranslationStatus::Translated => 'needs-review-translation',
        };
    }

    /**
     * Compact metadata a CAT tool will show as a note and we can read back.
     *
     * @param  MemoryRecord  $record  Record.
     */
    private function note(MemoryRecord $record): string
    {
        $parts = [
            'status='.$record->status->value,
            'locked='.($record->is_locked ? '1' : '0'),
            'provider='.$record->provider,
            'model='.$record->model,
            'context='.$record->context,
            'source_locale='.$record->source_locale,
        ];

        if ($record->status === TranslationStatus::Stale) {
            $parts[] = 'The source this translation was written for is no longer on the page.';
        }

        return implode('; ', $parts);
    }

    /**
     * Build a record from one trans-unit.
     *
     * @param  DOMElement  $unit  Unit.
     * @param  string  $source_locale  File-level source language.
     * @param  string  $locale  File-level target language.
     */
    private function recordFromUnit(DOMElement $unit, string $source_locale, string $locale): ?MemoryRecord
    {
        $source_node = $this->child($unit, 'source');
        $target_node = $this->child($unit, 'target');
        $note_node = $this->child($unit, 'note');
        $alt_node = $this->child($unit, 'alt-trans');

        $source_text = $source_node === null ? '' : WeglotMarkup::toMarkers($this->inlineFromXliff($source_node));
        $target = $target_node === null ? null : WeglotMarkup::toMarkers($this->inlineFromXliff($target_node));
        $target = $target === '' ? null : $target;
        $meta = $this->parseNote($note_node === null ? '' : $note_node->textContent); // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.

        if ('' !== ($meta['source_locale'] ?? '')) {
            $source_locale = Locales::normalize((string) $meta['source_locale']);
        }

        $automatic = $target;
        $manual = null;
        $status = TranslationStatus::tryFrom((string) ($meta['status'] ?? ''));

        $state = $target_node === null ? '' : $target_node->getAttribute('state');

        // Weglot says how a unit was translated in a `quality` attribute:
        // "Automatic" for machine output, anything else -- Manual, Reviewed,
        // Professional -- for a translation a person has signed off on.
        $quality = strtolower(trim($unit->getAttribute('quality')));
        $edited = $quality !== '' && $quality !== 'automatic';

        if ($edited || in_array($state, ['translated', 'final', 'signed-off'], true) || $status === TranslationStatus::Manual) {
            $manual = $target;
            $automatic = null;
            $status = $status ?? TranslationStatus::Manual;
        }

        if ($alt_node !== null) {
            $alt_target = $this->child($alt_node, 'target');
            if ($alt_target !== null) {
                $automatic = WeglotMarkup::toMarkers($this->inlineFromXliff($alt_target));
                $automatic = $automatic === '' ? null : $automatic;
            }
        }

        if ($status === null) {
            $status = $manual !== null ? TranslationStatus::Manual : TranslationStatus::Translated;
        }

        // Our own export writes the source hash as the unit id. Another tool's
        // id -- Weglot's row number, a CAT tool's counter -- is not a hash and
        // is not carried, so the importer computes the identity fresh rather
        // than reporting every unit as rehashed.
        $unit_id = $unit->getAttribute('id');
        $hash = preg_match('/^[0-9a-f]{64}$/', $unit_id) === 1 ? $unit_id : '';

        return MemoryRecord::fromArray(
            [
                'source_locale' => $source_locale,
                'source_hash' => $hash,
                'context' => (string) ($meta['context'] ?? ''),
                'source_text' => $source_text,
                'locale' => $locale,
                'automatic' => $automatic,
                'manual' => $manual,
                'status' => $status->value,
                'provider' => (string) ($meta['provider'] ?? ''),
                'model' => (string) ($meta['model'] ?? ''),
                'is_locked' => $meta['locked'] ?? ($manual !== null),
            ]
        );
    }

    /**
     * First child element of a given local name, namespace-insensitive.
     *
     * @param  DOMElement  $element  Parent element.
     * @param  string  $name  Local name.
     */
    private function child(DOMElement $element, string $name): ?DOMElement
    {
        foreach ($element->childNodes as $child) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
            if ($child instanceof DOMElement && $child->localName === $name) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
                return $child;
            }
        }

        return null;
    }

    /**
     * Read `key=value; key=value` notes back into a map.
     *
     * @param  string  $note  Note text.
     * @return array<string, string>
     */
    private function parseNote(string $note): array
    {
        $meta = [];

        foreach (explode(';', $note) as $part) {
            $part = trim($part);
            if (! str_contains($part, '=')) {
                continue;
            }

            [$key, $value] = array_map('trim', explode('=', $part, 2));
            $meta[$key] = $value;
        }

        return $meta;
    }

    /**
     * Turn our `data-lt` markers into XLIFF `<g>` / `<x>` tags.
     *
     * @param  string  $markup  Source or translation with markers.
     */
    private function inlineToXliff(string $markup): string
    {
        if (! str_contains($markup, InlineMarkup::ATTRIBUTE)) {
            return Xml::escape($markup);
        }

        $parsed = InlineMarkup::parse($markup);
        $out = Xml::escape($parsed['regions'][0] ?? '');
        $index = 0;

        foreach ($parsed['signature'] as $marker) {
            $index++;
            $region = Xml::escape($parsed['regions'][$index] ?? '');

            if (str_starts_with($marker, '/')) {
                $out .= '</g>'.$region;

                continue;
            }

            $parts = explode('#', $marker, 2);
            $tag = $parts[0];
            $id = $parts[1] ?? '0';

            if ($id === '?') {
                $out .= $region;

                continue;
            }

            if (ElementRules::isVoid(strtoupper($tag))) {
                $out .= sprintf('<x id="%s" ctype="x-html-%s"/>', Xml::escape($id), Xml::escape($tag));
            } else {
                $out .= sprintf('<g id="%s" ctype="x-html-%s">', Xml::escape($id), Xml::escape($tag));
            }

            $out .= $region;
        }

        return $out;
    }

    /**
     * Turn XLIFF `<g>` / `<x>` tags back into `data-lt` markers.
     *
     * @param  DOMNode  $node  Source or target element.
     */
    private function inlineFromXliff(DOMNode $node): string
    {
        $out = '';

        foreach ($node->childNodes as $child) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.
            if ($child instanceof DOMText) {
                $out .= $child->textContent; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.

                continue;
            }

            if (! $child instanceof DOMElement) {
                continue;
            }

            $name = $child->localName; // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- DOM API.

            if ($name === 'g') {
                $tag = $this->tagFromCtype($child->getAttribute('ctype'));
                $id = (int) $child->getAttribute('id');
                $out .= InlineMarkup::open($tag, $id);
                $out .= $this->inlineFromXliff($child);
                $out .= InlineMarkup::close($tag);

                continue;
            }

            if ($name === 'x' || $name === 'ph') {
                $tag = $this->tagFromCtype($child->getAttribute('ctype'));
                $id = (int) $child->getAttribute('id');
                $out .= InlineMarkup::void($tag, $id);
            }
        }

        return $out;
    }

    /**
     * Tag name stored in a ctype, or a reasonable fallback.
     *
     * @param  string  $ctype  XLIFF ctype.
     */
    private function tagFromCtype(string $ctype): string
    {
        if (str_starts_with($ctype, 'x-html-')) {
            $tag = substr($ctype, 7);

            return $tag === '' ? 'span' : $tag;
        }

        return match ($ctype) {
            'link' => 'a',
            'bold' => 'strong',
            'italic' => 'em',
            'lb' => 'br',
            'image' => 'img',
            default => 'span',
        };
    }

    /**
     * Whether a document declares a DTD before its root element.
     *
     * Read from the prolog only -- everything up to the first element -- so the
     * words "<!DOCTYPE" appearing inside a translation unit, which is entirely
     * possible in a file of strings taken from web pages, is content rather than
     * a declaration and does not get the file refused.
     *
     * @param  string  $contents  Raw file contents.
     */
    private function declaresDoctype(string $contents): bool
    {
        $prolog = substr($contents, 0, 4096);

        // Everything before the first element start tag that is not itself a
        // declaration, a processing instruction or a comment.
        if (preg_match('/<(?![?!])/', $prolog, $match, PREG_OFFSET_CAPTURE) === 1) {
            $prolog = substr($prolog, 0, (int) $match[0][1]);
        }

        return preg_match('/<!DOCTYPE/i', $prolog) === 1;
    }
}
