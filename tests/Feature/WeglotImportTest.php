<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Cache\Invalidator;
use CloudCatch\StatamicTranslator\Cache\TranslationCache;
use CloudCatch\StatamicTranslator\Database\SegmentRepository;
use CloudCatch\StatamicTranslator\Database\TranslationRepository;
use CloudCatch\StatamicTranslator\Dto\MemoryRecord;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Memory\CsvFormat;
use CloudCatch\StatamicTranslator\Memory\MemoryImporter;
use CloudCatch\StatamicTranslator\Memory\WeglotMarkup;
use CloudCatch\StatamicTranslator\Memory\XliffDocument;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\Sha256Hasher;
use CloudCatch\StatamicTranslator\Support\TextNormalizer;
use CloudCatch\StatamicTranslator\Tests\Support\MockProvider;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use CloudCatch\StatamicTranslator\Translation\TranslationService;

/**
 * A site leaving Weglot brings its translations along.
 *
 * The fixtures are cut from a real Weglot export of a live site: the XLIFF and
 * the CSV describe the same strings, so anything the two disagree on is a
 * reading error on our side.
 *
 * @covers \CloudCatch\StatamicTranslator\Memory\WeglotMarkup
 * @covers \CloudCatch\StatamicTranslator\Memory\XliffDocument
 * @covers \CloudCatch\StatamicTranslator\Memory\CsvFormat
 */
final class WeglotImportTest extends TestCase
{
    private const XLIFF = __DIR__.'/../Fixtures/weglot-en_es.xliff';

    private const CSV = __DIR__.'/../Fixtures/weglot-en_es.csv';

    private SegmentRepository $segments;

    private TranslationRepository $translations;

    private MemoryImporter $importer;

    private MockProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();
        Hooks::flush();

        Options::set([
            'source' => 'en',
            'enabled' => ['es'],
            'immediate' => true,
        ]);

        $this->segments = new SegmentRepository;
        $this->translations = new TranslationRepository;
        $this->importer = new MemoryImporter(
            $this->segments,
            $this->translations,
            new LanguageConfigRepository,
            new TextNormalizer,
            new Sha256Hasher,
            new Invalidator($this->app->make(TranslationCache::class))
        );
        $this->provider = $this->useMockProvider(new MockProvider(transform: fn (string $t): string => $t));
    }

    public function test_weglot_markers_are_rewritten_as_ours(): void
    {
        $this->assertSame(
            'Read our <a data-lt="0">pricing guide</a> today.',
            WeglotMarkup::toMarkers('Read our <a wg-1="">pricing guide</a> today.')
        );

        // One-based becomes zero-based, a self-closed void keeps one marker,
        // and text between markers is character-encoded the way ours is.
        $this->assertSame(
            'Fish &amp; chips<br data-lt="0"><a data-lt="1">here &gt;</a>',
            WeglotMarkup::toMarkers('Fish & chips<br wg-1=""/><a wg-2="">here ></a>')
        );

        $this->assertSame('Plain text > untouched', WeglotMarkup::toMarkers('Plain text > untouched'));
        $this->assertSame('<b>kept</b>', WeglotMarkup::toMarkers('<b>kept</b>'), 'Ordinary HTML without Weglot numbering is not ours to rewrite.');
    }

    public function test_weglot_xliff_units_read_as_our_records(): void
    {
        $records = $this->records((new XliffDocument)->stream(self::XLIFF));

        $this->assertCount(12, $records);

        $linked = $records['<a data-lt="0">Conservation Science</a><span data-lt="1">, </span><a data-lt="2">Ocean Life</a>'] ?? null;
        $this->assertInstanceOf(MemoryRecord::class, $linked);
        $this->assertSame('<a data-lt="0">Ciencia de la conservación</a><span data-lt="1">, </span><a data-lt="2">Vida marina</a>', $linked->automatic);
        $this->assertNull($linked->manual, 'Weglot quality "Automatic" is machine output.');
        $this->assertSame('', $linked->source_hash, 'A Weglot row number is not a source hash.');
        $this->assertSame('en', $linked->source_locale);
        $this->assertSame('es', $linked->locale);

        $broken = $records['of all marine life depends<br data-lt="0"> on coral reefs'] ?? null;
        $this->assertInstanceOf(MemoryRecord::class, $broken);
        $this->assertSame('La vida marina en su conjunto depende<br data-lt="0"> de los arrecifes de coral', $broken->automatic, 'Weglot self-closes the <br> in the target only.');

        $this->assertArrayHasKey('Donate', $records);
        $this->assertSame('Donar', $records['Donate']->automatic);
    }

    public function test_weglot_csv_reads_the_same_records_as_the_xliff(): void
    {
        $xliff = $this->records((new XliffDocument)->stream(self::XLIFF));
        $csv = $this->records((new CsvFormat)->stream(self::CSV));

        $this->assertCount(13, $csv);

        $shared = 0;
        foreach ($csv as $source => $record) {
            if (! isset($xliff[$source])) {
                continue;
            }

            $shared++;
            $this->assertSame($xliff[$source]->automatic, $record->automatic, $source);
            $this->assertSame($xliff[$source]->source_locale, $record->source_locale);
            $this->assertSame($xliff[$source]->locale, $record->locale);
        }

        $this->assertSame(12, $shared, 'Every CSV row the XLIFF also carries must read identically.');

        // The one CSV-only row is a cell that spans eight lines.
        $paged = array_diff_key($csv, $xliff);
        $this->assertCount(1, $paged);
        $this->assertStringContainsString('<a data-lt="7">28</a>', array_key_first($paged));
    }

    public function test_weglot_xliff_imports_without_rejections(): void
    {
        $report = $this->importer->import(new XliffDocument, $this->fixture(self::XLIFF));

        $this->assertSame(12, $report['created']);
        $this->assertSame(0, $report['invalid'], implode("\n", $report['messages']));
        $this->assertSame(0, $report['rehashed'], 'Foreign unit ids must not be reported as stale hashes.');
    }

    public function test_weglot_csv_imports_without_rejections(): void
    {
        $report = $this->importer->import(new CsvFormat, $this->fixture(self::CSV));

        $this->assertSame(13, $report['created']);
        $this->assertSame(0, $report['invalid'], implode("\n", $report['messages']));
    }

    public function test_imported_weglot_translations_are_served_on_render(): void
    {
        $this->importer->import(new XliffDocument, $this->fixture(self::XLIFF));
        $this->app->make(TranslationCache::class)->flush();

        $html = '<div>'
            .'<p><em class="lead">Fish can recover with protection</em>.</p>'
            .'<p>of all marine life depends<br> on coral reefs</p>'
            .'<button type="submit">Donate</button>'
            .'<img src="reef.jpg" alt="Sunset over the ocean">'
            .'</div>';

        $out = $this->service()->translateHtml($html, 'es');

        $this->assertStringContainsString('<em class="lead">Los peces pueden recuperarse si se les protege</em>.', $out);
        $this->assertStringContainsString('La vida marina en su conjunto depende<br> de los arrecifes de coral', $out);
        $this->assertStringContainsString('>Donar<', $out);
        $this->assertStringContainsString('alt="Puesta de sol sobre el mar"', $out);
        $this->assertSame(0, $this->provider->batch_calls, 'Strings Weglot already translated must not be bought again.');
    }

    public function test_a_reviewed_weglot_row_lands_as_a_manual_translation(): void
    {
        $csv = "id;language_from;language_to;word_from;word_to;type;quality;created_at;assignee;url\n"
            ."1;en;es;Donate;Donar;Text;Automatic;;;/\n"
            ."2;en;es;Contact us;Contáctanos;Text;Manual;;;/\n"
            ."3;en;es;Our work;Nuestro trabajo;Text;Reviewed;;;/\n";

        $parsed = (new CsvFormat)->parse($csv);
        $this->assertSame(0, $parsed['invalid']);

        $records = [];
        foreach ($parsed['records'] as $record) {
            $records[$record->source_text] = $record;
        }

        $this->assertSame('Donar', $records['Donate']->automatic);
        $this->assertNull($records['Donate']->manual);

        $this->assertNull($records['Contact us']->automatic);
        $this->assertSame('Contáctanos', $records['Contact us']->manual);
        $this->assertTrue($records['Contact us']->is_locked);

        $this->assertSame('Nuestro trabajo', $records['Our work']->manual);
    }

    public function test_a_reviewed_weglot_xliff_unit_lands_as_a_manual_translation(): void
    {
        $xliff = '<?xml version="1.0"?><xliff xmlns="urn:oasis:names:tc:xliff:document:1.2" version="1.2">'
            .'<file datatype="plaintext" original="1.xliff" source-language="en" target-language="es"><body>'
            .'<trans-unit id="1" resname="Contact us" type="Text" quality="Manual"><source>Contact us</source><target>Contáctanos</target></trans-unit>'
            .'<trans-unit id="2" resname="Donate" type="Text" quality="Automatic"><source>Donate</source><target>Donar</target></trans-unit>'
            .'</body></file></xliff>';

        $records = $this->records((new XliffDocument)->parse($xliff)['records']);

        $this->assertSame('Contáctanos', $records['Contact us']->manual);
        $this->assertNull($records['Contact us']->automatic);
        $this->assertSame('Donar', $records['Donate']->automatic);
        $this->assertNull($records['Donate']->manual);
    }

    public function test_csv_row_estimate_ignores_line_breaks_inside_cells(): void
    {
        $contents = $this->fixture(self::CSV);
        $format = new CsvFormat;

        // Header plus thirteen rows; one row has two cells that each span
        // eight lines, so a bare newline count would say twice as many.
        $this->assertSame(28, substr_count($contents, "\n"));

        foreach ([7, 64, 1000, strlen($contents)] as $size) {
            $carry = '';
            $count = 0;
            foreach (str_split($contents, $size) as $block) {
                $count += $format->countHint($block, $carry);
            }

            $this->assertSame(14, $count, "Block size {$size}");
        }
    }

    public function test_comma_files_still_read(): void
    {
        $csv = "source,locale,automatic\n\"Add to cart, now\",es,\"Añadir al carrito, ahora\"\n";

        $parsed = (new CsvFormat)->parse($csv);

        $this->assertCount(1, $parsed['records']);
        $this->assertSame('Add to cart, now', $parsed['records'][0]->source_text);
        $this->assertSame('Añadir al carrito, ahora', $parsed['records'][0]->automatic);
    }

    /**
     * Contents of a fixture file.
     *
     * @param  string  $path  Fixture path.
     */
    private function fixture(string $path): string
    {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents, WordPressVIPMinimum.Performance.FetchingRemoteData.FileGetContentsUnknown -- Local test fixture.
        return (string) file_get_contents($path);
    }

    /**
     * Records keyed by source text, failing on anything the format rejected.
     *
     * @param  iterable<MemoryRecord|string>  $stream  Records or rejection messages.
     * @return array<string, MemoryRecord>
     */
    private function records(iterable $stream): array
    {
        $records = [];

        foreach ($stream as $item) {
            $this->assertInstanceOf(MemoryRecord::class, $item, is_string($item) ? $item : '');
            $records[$item->source_text] = $item;
        }

        return $records;
    }

    /**
     * A translation service pointed at this test's tables.
     */
    private function service(): TranslationService
    {
        return $this->app->make(TranslationService::class);
    }
}
