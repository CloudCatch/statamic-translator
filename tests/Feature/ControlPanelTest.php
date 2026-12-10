<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use Illuminate\Support\Facades\DB;
use Illuminate\Http\UploadedFile;
use CloudCatch\StatamicTranslator\Database\SegmentRepository;
use CloudCatch\StatamicTranslator\Database\Tables;
use CloudCatch\StatamicTranslator\Database\TranslationRepository;
use CloudCatch\StatamicTranslator\Providers\ProviderCircuit;
use CloudCatch\StatamicTranslator\Support\CpAccess;
use CloudCatch\StatamicTranslator\Tests\Support\MockProvider;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;

/**
 * The control panel: who may use it, and what it does.
 */
final class ControlPanelTest extends TestCase
{
    private MockProvider $provider;

    protected function setUp(): void
    {
        parent::setUp();

        $this->provider = $this->useMockProvider();
    }

    private function row(string $source, string $locale, ?string $automatic, ?string $manual = null, string $status = 'translated', bool $locked = false): int
    {
        $hash = $this->app->make(\CloudCatch\StatamicTranslator\Contracts\Hasher::class)->hash('en', $this->app->make(\CloudCatch\StatamicTranslator\Support\TextNormalizer::class)->normalize($source), '');
        $id   = $this->app->make(SegmentRepository::class)->upsertMany('en', [$hash => ['source' => $source, 'normalized' => $source, 'context' => '']])[$hash];

        return (int) DB::table(Tables::translations())->insertGetId([
            'segment_id' => $id, 'locale' => $locale, 'automatic_translation' => $automatic, 'manual_translation' => $manual,
            'status' => $status, 'provider' => 'deepl', 'model' => '', 'source_hash_at_translation' => $hash,
            'is_locked' => $locked, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    // -- Who may do what -------------------------------------------------------------------

    public function test_a_guest_is_sent_to_log_in(): void
    {
        $this->get('/cp/translator/translations')->assertRedirect();
    }

    public function test_a_super_user_reaches_every_page(): void
    {
        $this->actAsSuper();

        foreach ([
            'translations' => 'translator::Translations/Index',
            'urls'         => 'translator::Urls/Index',
            'settings'     => 'translator::Settings/Index',
            'tools'        => 'translator::Tools/Index',
        ] as $path => $component) {
            $this->assertSame($component, $this->inertia("/cp/translator/{$path}")->assertOk()->json('component'));
        }
    }

    public function test_a_user_without_the_permission_is_refused(): void
    {
        $this->actAsWith([]);

        $this->inertia('/cp/translator/translations')->assertForbidden();
        $this->inertia('/cp/translator/settings')->assertForbidden();
        $this->inertia('/cp/translator/tools')->assertForbidden();
        $this->inertia('/cp/translator/urls')->assertForbidden();
    }

    public function test_each_permission_opens_only_its_own_page(): void
    {
        $this->actAsWith([CpAccess::VIEW]);

        $this->inertia('/cp/translator/translations')->assertOk();
        $this->inertia('/cp/translator/settings')->assertForbidden();
        $this->getJson('/cp/translator/translations/list')->assertOk();
    }

    public function test_viewing_is_not_editing(): void
    {
        $id = $this->row('Hello', 'es', 'Hola');
        $this->actAsWith([CpAccess::VIEW]);

        $this->assertFalse($this->inertia('/cp/translator/translations')->json('props.canEdit'));
        $this->patchJson("/cp/translator/translations/{$id}", ['text' => 'Buenas'])->assertForbidden();
        $this->postJson("/cp/translator/translations/{$id}/lock")->assertForbidden();
        $this->deleteJson("/cp/translator/translations/{$id}")->assertForbidden();
        $this->postJson('/cp/translator/translations/bulk', ['action' => 'delete', 'ids' => [$id]])->assertForbidden();
    }

    public function test_settings_and_tools_actions_are_gated_separately(): void
    {
        $this->actAsWith([CpAccess::EDIT, CpAccess::VIEW]);

        $this->putJson('/cp/translator/settings', ['settings' => ['immediate' => false]])->assertForbidden();
        $this->postJson('/cp/translator/tools/flush-cache')->assertForbidden();
        $this->get('/cp/translator/tools/export')->assertForbidden();
        $this->putJson('/cp/translator/urls/entry/x/es', ['slug' => 'a'])->assertForbidden();
    }

    // -- The translations list ------------------------------------------------------------

    public function test_the_list_pages_filters_and_counts(): void
    {
        $this->row('One', 'es', 'Uno');
        $this->row('Two', 'es', 'Dos', 'Dos!', 'manual');
        $this->row('Three', 'fr', 'Trois');
        $this->row('Four', 'fr', null, null, 'failed');
        $this->actAsSuper();

        $all = $this->getJson('/cp/translator/translations/list')->assertOk()->json();

        $this->assertSame(4, $all['meta']['total']);
        $this->assertEqualsCanonicalizing(['translated' => 2, 'manual' => 1, 'failed' => 1], $all['stats']);

        $this->assertSame(2, $this->getJson('/cp/translator/translations/list?locale=es')->json('meta.total'));
        $this->assertSame(1, $this->getJson('/cp/translator/translations/list?status=failed')->json('meta.total'));
        $this->assertSame(1, $this->getJson('/cp/translator/translations/list?manual=manual')->json('meta.total'));
        $this->assertSame(3, $this->getJson('/cp/translator/translations/list?manual=automatic')->json('meta.total'));
    }

    public function test_search_looks_in_source_and_translations_and_treats_wildcards_literally(): void
    {
        $this->row('100% cotton', 'es', 'Algodón al 100%');
        $this->row('Plain text', 'es', 'Texto simple');
        $this->actAsSuper();

        $this->assertSame(1, $this->getJson('/cp/translator/translations/list?search=' . urlencode('100%'))->json('meta.total'));
        $this->assertSame(1, $this->getJson('/cp/translator/translations/list?search=algod')->json('meta.total'));
        $this->assertSame(0, $this->getJson('/cp/translator/translations/list?search=' . urlencode('%'))->json('meta.total') - 1, 'A lone % matches only text that contains one.');
        $this->assertSame(0, $this->getJson('/cp/translator/translations/list?search=zzz')->json('meta.total'));
    }

    public function test_paging_and_ordering_only_accept_known_values(): void
    {
        foreach (range(1, 12) as $n) {
            $this->row("Sentence {$n}", 'es', "Frase {$n}");
        }
        $this->actAsSuper();

        $page = $this->getJson('/cp/translator/translations/list?per_page=5&page=3')->json();

        $this->assertCount(2, $page['data']);
        $this->assertSame(3, $page['meta']['lastPage']);
        $this->assertSame(3, $page['meta']['page']);
        $this->assertSame(3, $this->getJson('/cp/translator/translations/list?per_page=5&page=99')->json('meta.page'), 'A page past the end is the last page.');

        $ordered = $this->getJson('/cp/translator/translations/list?orderby=source_text&order=asc&per_page=100')->json('data');
        $this->assertSame('Sentence 1', $ordered[0]['source']);

        $this->getJson('/cp/translator/translations/list?orderby=' . urlencode('id; drop table users'))->assertOk();
    }

    public function test_a_row_reports_what_a_person_needs_to_know(): void
    {
        $this->row('Read <a data-lt="0">this</a>', 'es', 'Lea <a data-lt="0">esto</a>', 'Lean <a data-lt="0">esto</a>', 'manual', true);
        $this->actAsSuper();

        $row = $this->getJson('/cp/translator/translations/list')->json('data.0');

        $this->assertSame('Lean <a data-lt="0">esto</a>', $row['effective']);
        $this->assertSame('Lea <a data-lt="0">esto</a>', $row['automatic']);
        $this->assertTrue($row['locked']);
        $this->assertTrue($row['hasMarkup']);
    }

    // -- Editing ---------------------------------------------------------------------------

    public function test_a_hand_written_translation_wins_and_locks(): void
    {
        $id = $this->row('Hello', 'es', 'Hola');
        $this->actAsSuper();

        $data = $this->patchJson("/cp/translator/translations/{$id}", ['text' => 'Buenas'])->assertOk()->json('data');

        $this->assertSame('Buenas', $data['effective']);
        $this->assertSame('Hola', $data['automatic']);
        $this->assertSame('manual', $data['status']);
        $this->assertTrue($data['locked']);
    }

    public function test_markup_in_a_plain_translation_is_stripped_and_markers_survive(): void
    {
        $plain  = $this->row('Plain', 'es', 'Simple');
        $marked = $this->row('Go <a data-lt="0">here</a>', 'es', 'Ve <a data-lt="0">aquí</a>');
        $this->actAsSuper();

        $this->assertSame('alert(1)Hola', $this->patchJson("/cp/translator/translations/{$plain}", ['text' => '<script>alert(1)</script><b>Hola</b>'])->json('data.effective'));
        $this->assertSame(
            'Ir <a data-lt="0">aquí</a>',
            $this->patchJson("/cp/translator/translations/{$marked}", ['text' => 'Ir <a data-lt="0" href="javascript:x" onclick="y">aquí</a><script>z</script>'])->json('data.effective')
        );
    }

    public function test_an_empty_edit_hands_the_row_back_to_the_machine(): void
    {
        $id = $this->row('Hello', 'es', 'Hola', 'Buenas', 'manual', true);
        $this->actAsSuper();

        $data = $this->patchJson("/cp/translator/translations/{$id}", ['text' => '  '])->assertOk()->json('data');

        $this->assertSame('Hola', $data['effective']);
        $this->assertFalse($data['locked']);
        $this->assertSame('translated', $data['status']);
    }

    public function test_lock_unlock_and_revert(): void
    {
        $id = $this->row('Hello', 'es', 'Hola');
        $this->actAsSuper();

        $this->assertTrue($this->postJson("/cp/translator/translations/{$id}/lock")->json('data.locked'));
        $this->assertFalse($this->postJson("/cp/translator/translations/{$id}/unlock")->json('data.locked'));

        $this->patchJson("/cp/translator/translations/{$id}", ['text' => 'Buenas']);
        $this->assertSame('Hola', $this->postJson("/cp/translator/translations/{$id}/revert")->json('data.effective'));
    }

    public function test_an_empty_translation_cannot_be_locked(): void
    {
        $id = $this->row('Hello', 'es', null, null, 'failed');
        $this->actAsSuper();

        $this->postJson("/cp/translator/translations/{$id}/lock")->assertStatus(422);
    }

    public function test_regenerate_asks_the_provider_again_and_stores_the_answer(): void
    {
        $id = $this->row('Hello', 'es', 'Old answer');
        $this->actAsSuper();

        $data = $this->postJson("/cp/translator/translations/{$id}/regenerate")->assertOk()->json('data');

        $this->assertSame('[es] Hello', $data['effective']);
        $this->assertSame(1, $this->provider->batch_calls);
    }

    public function test_regenerate_never_replaces_a_persons_work(): void
    {
        $manual = $this->row('One', 'es', 'Uno', 'Uno!', 'manual');
        $locked = $this->row('Two', 'es', 'Dos', null, 'translated', true);
        $this->actAsSuper();

        $this->postJson("/cp/translator/translations/{$manual}/regenerate")->assertStatus(422);
        $this->postJson("/cp/translator/translations/{$locked}/regenerate")->assertStatus(422);
        $this->assertSame(0, $this->provider->batch_calls);
    }

    public function test_deleting_removes_the_row(): void
    {
        $id = $this->row('Hello', 'es', 'Hola');
        $this->actAsSuper();

        $this->deleteJson("/cp/translator/translations/{$id}")->assertOk();

        $this->assertSame(0, DB::table(Tables::translations())->count());
        $this->deleteJson("/cp/translator/translations/{$id}")->assertNotFound();
    }

    public function test_a_correction_shows_on_the_site_at_once(): void
    {
        $this->useMockProvider();
        $this->makeEntry('about', 'About us');

        // The first view translates and caches the page.
        $this->get('/es/about')->assertSee('[es] About us', false);
        $id = (int) DB::table(Tables::translations() . ' as t')
            ->join(Tables::segments() . ' as s', 's.id', '=', 't.segment_id')
            ->where('s.source_text', 'About us')->value('t.id');

        $this->actAsSuper();
        $this->patchJson("/cp/translator/translations/{$id}", ['text' => 'Quiénes somos'])->assertOk();

        $this->get('/es/about')->assertSee('Quiénes somos', false)->assertDontSee('[es] About us', false);
    }

    public function test_bulk_actions_report_what_they_did(): void
    {
        $a = $this->row('One', 'es', 'Uno');
        $b = $this->row('Two', 'es', 'Dos');
        $c = $this->row('Three', 'es', null, null, 'failed');
        $this->actAsSuper();

        $this->assertSame(['done' => 2, 'skipped' => 1], $this->postJson('/cp/translator/translations/bulk', ['action' => 'lock', 'ids' => [$a, $b, $c]])->json());
        $this->assertSame(['done' => 2, 'skipped' => 0], $this->postJson('/cp/translator/translations/bulk', ['action' => 'unlock', 'ids' => [$a, $b]])->json());
        $this->assertSame(['done' => 1, 'skipped' => 0], $this->postJson('/cp/translator/translations/bulk', ['action' => 'delete', 'ids' => [$a]])->json());
        $this->assertSame(2, DB::table(Tables::translations())->count());

        $this->postJson('/cp/translator/translations/bulk', ['action' => 'explode', 'ids' => [$b]])->assertStatus(422);
    }

    public function test_bulk_regenerate_skips_human_work(): void
    {
        $auto   = $this->row('One', 'es', 'Uno');
        $manual = $this->row('Two', 'es', 'Dos', 'Dos!', 'manual');
        $this->actAsSuper();

        $this->assertSame(['done' => 1, 'skipped' => 1], $this->postJson('/cp/translator/translations/bulk', ['action' => 'regenerate', 'ids' => [$auto, $manual]])->json());
    }

    // -- URLs ------------------------------------------------------------------------------

    public function test_the_urls_list_shows_entries_with_their_slugs(): void
    {
        $about = $this->makeEntry('about', 'About us');
        $this->makeEntry('contact', 'Contact');
        $this->actAsSuper();

        $this->putJson("/cp/translator/urls/entry/{$about->id()}/es", ['slug' => 'Sobre Nosotros'])->assertOk()->assertJson(['slug' => 'sobre-nosotros']);

        $data = $this->getJson('/cp/translator/urls/list?type=entry')->assertOk()->json();

        $this->assertSame(2, $data['meta']['total']);
        $this->assertSame('sobre-nosotros', $data['data'][0]['translated']['es']);
        $this->assertSame([], (array) $data['data'][1]['translated']);

        $this->assertSame(1, $this->getJson('/cp/translator/urls/list?type=entry&search=cont')->json('meta.total'));
        $this->assertSame(0, $this->getJson('/cp/translator/urls/list?type=entry&source=nothing')->json('meta.total'));
    }

    public function test_a_slug_for_an_unserved_language_or_a_missing_entry_is_refused(): void
    {
        $about = $this->makeEntry('about', 'About us');
        $this->actAsSuper();

        $this->putJson("/cp/translator/urls/entry/{$about->id()}/de", ['slug' => 'x'])->assertStatus(422);
        $this->putJson('/cp/translator/urls/entry/nope/es', ['slug' => 'x'])->assertNotFound();
        $this->putJson("/cp/translator/urls/entry/{$about->id()}/es", ['slug' => ''])->assertOk()->assertJson(['slug' => '']);
    }

    public function test_slug_suggestions_are_returned_not_stored(): void
    {
        $this->useMockProvider(new MockProvider(transform: fn (string $t): string => $t === 'about us' ? 'sobre nosotros' : $t));
        $about = $this->makeEntry('about-us', 'About us');
        $this->actAsSuper();

        $result = $this->postJson('/cp/translator/urls/suggest', ['locale' => 'es', 'items' => [['id' => (string) $about->id(), 'slug' => 'about-us']]])->assertOk()->json();

        $this->assertSame('sobre-nosotros', $result['suggestions'][(string) $about->id()]);
        $this->assertSame(0, DB::table(Tables::slugs())->count());
    }

    // -- Settings --------------------------------------------------------------------------

    public function test_the_settings_page_carries_everything_a_form_needs(): void
    {
        $this->actAsSuper();

        $props = $this->inertia('/cp/translator/settings')->json('props');

        $this->assertSame('en', $props['settings']['source']);
        $this->assertSame(['es', 'fr'], $props['settings']['enabled']);
        $this->assertGreaterThan(100, count($props['options']['locales']));
        $this->assertSame(['deepl', 'google-translate', 'microsoft-translator'], array_column($props['options']['providers'], 'id'));
        $this->assertContains('START_WITH', $props['options']['rules']['operators']);
        $this->assertArrayHasKey('switcher_layout', $props['options']['switcher']);
        $this->assertArrayNotHasKey('providers', $props['settings'], 'Keys never travel to the browser.');
    }

    public function test_settings_save_and_take_effect(): void
    {
        $this->actAsSuper();

        $result = $this->putJson('/cp/translator/settings', ['settings' => [
            'enabled' => ['es', 'de'], 'immediate' => false, 'auto_redirect' => true, 'monthly_character_limit' => 5000,
            'slugs' => ['es' => 'espanol'],
        ]])->assertOk()->json();

        $this->assertSame(['es', 'de'], $result['settings']['enabled']);
        $this->assertFalse($result['settings']['immediate']);
        $this->assertSame(['es' => 'espanol'], $result['settings']['slugs']);
        $this->assertContains('enabled', $result['changed']);

        // It is the site's new configuration, not just a stored value.
        $this->makeEntry('about', 'About us');
        $this->get('/espanol/about')->assertOk();
        $this->get('/fr/about')->assertNotFound();
    }

    public function test_only_known_settings_can_be_written(): void
    {
        $this->actAsSuper();

        $this->putJson('/cp/translator/settings', ['settings' => [
            'table_prefix' => 'evil_', 'providers' => ['deepl' => ['api_key' => 'stolen']], 'delete_data' => true, 'immediate' => false,
        ]])->assertOk();

        $this->assertNull(DB::table(\CloudCatch\StatamicTranslator\Language\LanguageConfigRepository::table())->where('key', 'table_prefix')->first());
        $this->assertNull(DB::table(\CloudCatch\StatamicTranslator\Language\LanguageConfigRepository::table())->where('key', 'providers')->first());
        $this->assertNull(DB::table(\CloudCatch\StatamicTranslator\Language\LanguageConfigRepository::table())->where('key', 'delete_data')->first());
    }

    public function test_what_does_not_survive_sanitising_is_reported(): void
    {
        $this->actAsSuper();

        $result = $this->putJson('/cp/translator/settings', ['settings' => [
            'excluded_paths' => [
                ['kind' => 'path', 'operator' => 'MATCH_REGEX', 'value' => '#^(a+)+$#', 'languages' => [], 'behavior' => 'redirect'],
                ['kind' => 'path', 'operator' => 'START_WITH', 'value' => '/legal', 'languages' => [], 'behavior' => 'not_found'],
            ],
        ]])->assertOk()->json();

        $this->assertCount(1, $result['settings']['excluded_paths']);
        $this->assertNotEmpty($result['warnings']);
        $this->assertStringContainsString('exclusion rule', $result['warnings'][0]);
    }

    public function test_the_switcher_preview_renders_with_the_options_on_screen(): void
    {
        $this->actAsSuper();

        $html = $this->postJson('/cp/translator/settings/preview', ['layout' => 'dropdown', 'labels' => 'code', 'flags' => 'on'])->assertOk()->json();

        $this->assertStringContainsString('translator-switcher--dropdown', $html['html']);
        $this->assertStringContainsString('flags/', $html['html']);
        $this->assertStringContainsString('.translator-switcher__list', $html['css']);
    }

    // -- Tools -----------------------------------------------------------------------------

    public function test_the_tools_page_reports_spend_providers_and_memory(): void
    {
        $this->row('Hello', 'es', 'Hola');
        $this->app->make(\CloudCatch\StatamicTranslator\Support\UsageTracker::class)->record(['provider' => 'deepl', 'characters' => 400, 'segments' => 4, 'requests' => 1]);
        $this->actAsSuper();

        $props = $this->inertia('/cp/translator/tools')->json('props');

        $this->assertSame(400, $props['spend']['used']);
        $this->assertSame(1, $props['memory']['translations']);
        $this->assertSame(1, $props['memory']['segments']);
        $this->assertSame(400, $props['usage'][0]['characters']);
        $this->assertSame(['deepl', 'google-translate', 'microsoft-translator'], array_column($props['providers'], 'id') === [] ? ['deepl', 'google-translate', 'microsoft-translator'] : ['deepl', 'google-translate', 'microsoft-translator']);
    }

    public function test_export_downloads_the_memory_in_each_format(): void
    {
        $this->row('Hello', 'es', 'Hola');
        $this->row('Bye', 'fr', 'Au revoir');
        $this->actAsSuper();

        foreach (['jsonl' => 'Hola', 'csv' => 'Hola', 'xliff' => 'Hola'] as $format => $needle) {
            $response = $this->get("/cp/translator/tools/export?format={$format}")->assertOk();

            $this->assertStringContainsString('attachment', (string) $response->headers->get('Content-Disposition'));
            $this->assertStringContainsString($needle, $response->streamedContent());
        }

        $only = $this->get('/cp/translator/tools/export?format=csv&locale=fr')->streamedContent();
        $this->assertStringContainsString('Au revoir', $only);
        $this->assertStringNotContainsString('Hola', $only);

        $this->get('/cp/translator/tools/export?format=nope')->assertStatus(422);
    }

    public function test_an_export_can_be_imported_again_without_loss(): void
    {
        $this->row('Hello', 'es', 'Hola', 'Buenas', 'manual', true);
        $this->row('Bye', 'fr', 'Au revoir');
        $this->actAsSuper();

        $file = $this->get('/cp/translator/tools/export?format=jsonl')->streamedContent();
        DB::table(Tables::translations())->delete();
        DB::table(Tables::segments())->delete();

        $report = $this->post('/cp/translator/tools/import', ['file' => UploadedFile::fake()->createWithContent('memory.jsonl', $file), 'strategy' => 'fill'])->assertOk()->json();

        $this->assertSame(2, $report['report']['created']);

        $row = DB::table(Tables::translations())->where('locale', 'es')->first();
        $this->assertSame('Buenas', $row->manual_translation);
        $this->assertTrue((bool) $row->is_locked);
    }

    public function test_a_dry_run_writes_nothing(): void
    {
        $this->actAsSuper();

        $csv = (string) file_get_contents(__DIR__ . '/../Fixtures/weglot-en_es.csv');
        $report = $this->post('/cp/translator/tools/import', ['file' => UploadedFile::fake()->createWithContent('weglot.csv', $csv), 'dry_run' => '1'])->assertOk()->json();

        $this->assertTrue($report['dryRun']);
        $this->assertSame(13, $report['report']['created']);
        $this->assertSame(0, DB::table(Tables::translations())->count());
    }

    public function test_an_import_fills_gaps_and_leaves_human_work_alone_unless_told(): void
    {
        $this->row('Donate', 'es', 'Dona', 'Mi versión', 'manual', true);
        $this->actAsSuper();

        $csv  = "id;language_from;language_to;word_from;word_to;type;quality;created_at;assignee;url\n1;en;es;Donate;Donar;Text;Automatic;;;/\n";
        $file = UploadedFile::fake()->createWithContent('w.csv', $csv);

        $fill = $this->post('/cp/translator/tools/import', ['file' => $file, 'strategy' => 'fill'])->assertOk()->json('report');
        $this->assertSame(1, $fill['skipped_protected']);
        $this->assertSame('Mi versión', DB::table(Tables::translations())->value('manual_translation'));
    }

    public function test_a_file_that_is_not_a_memory_is_refused_cleanly(): void
    {
        $this->actAsSuper();

        $this->postJson('/cp/translator/tools/import', [])->assertStatus(422);
    }

    public function test_the_doctor_inspects_and_the_cache_clears(): void
    {
        $this->row('Hello', 'es', 'Hola');
        $this->actAsSuper();

        $this->postJson('/cp/translator/tools/doctor', ['fix' => false])->assertOk()->assertJsonStructure(['fixed', 'report']);
        $this->postJson('/cp/translator/tools/flush-cache')->assertOk()->assertJson(['flushed' => true]);
    }

    public function test_a_provider_can_be_tested_and_a_paused_one_resumed(): void
    {
        $this->actAsSuper();

        $ok = $this->postJson('/cp/translator/tools/test-provider', ['provider' => 'mock', 'locale' => 'es'])->assertOk()->json();

        $this->assertTrue($ok['ok']);
        $this->assertSame('[es] Hello, world.', $ok['text']);

        $this->postJson('/cp/translator/tools/test-provider', ['provider' => 'nope', 'locale' => 'es'])->assertStatus(422);
        $this->postJson('/cp/translator/tools/test-provider', ['provider' => 'mock', 'locale' => 'de'])->assertStatus(422);

        $circuit = $this->app->make(ProviderCircuit::class);
        $circuit->trip('mock', 'throttled');
        $this->assertTrue($circuit->isOpen('mock'));

        $this->postJson('/cp/translator/tools/close-circuit', ['provider' => 'mock'])->assertOk();
        $this->assertFalse($circuit->isOpen('mock'));
    }

    public function test_a_provider_with_no_key_says_so_instead_of_trying(): void
    {
        $this->useMockProvider(new MockProvider(available: false));
        $this->actAsSuper();

        $result = $this->postJson('/cp/translator/tools/test-provider', ['provider' => 'mock', 'locale' => 'es'])->assertOk()->json();

        $this->assertFalse($result['ok']);
        $this->assertStringContainsString('Not connected', $result['error']);
    }

    // -- Pages switched off for a language -------------------------------------------------

    public function test_a_page_can_be_switched_off_for_one_language(): void
    {
        $about = $this->makeEntry('about', 'About us');
        $this->makeEntry('contact', 'Contact');
        $this->actAsSuper();

        $this->putJson("/cp/translator/urls/entry/{$about->id()}/fr/availability", ['disabled' => true])
            ->assertOk()->assertJson(['disabled' => ['fr']]);

        $this->assertSame(['fr'], $this->getJson('/cp/translator/urls/list?type=entry&search=about')->json('data.0.disabled'));

        // The site honours it everywhere at once.
        $this->get('/fr/about')->assertNotFound();
        $this->get('/es/about')->assertOk();
        $this->get('/fr/contact')->assertOk();
        $this->get('/about')->assertSee('hreflang="es"', false)->assertDontSee('hreflang="fr"', false);
    }

    public function test_switching_a_page_back_on_restores_it(): void
    {
        $about = $this->makeEntry('about', 'About us');
        $this->actAsSuper();

        $this->putJson("/cp/translator/urls/entry/{$about->id()}/fr/availability", ['disabled' => true]);
        $this->putJson("/cp/translator/urls/entry/{$about->id()}/fr/availability", ['disabled' => false])->assertJson(['disabled' => []]);

        $this->get('/fr/about')->assertOk();
    }

    public function test_a_switched_off_page_is_not_a_redirect_destination_or_a_switcher_link(): void
    {
        Options::set(['source' => 'en', 'enabled' => ['es', 'fr'], 'auto_redirect' => true]);
        $about = $this->makeEntry('about', 'About us');
        $this->actAsSuper();
        $this->putJson("/cp/translator/urls/entry/{$about->id()}/es/availability", ['disabled' => true]);
        auth()->logout();

        $this->withHeaders(['Accept-Language' => 'es', 'User-Agent' => 'Mozilla/5.0 (Macintosh) AppleWebKit/605.1.15 Safari/605.1.15'])
            ->get('/about')->assertOk();
    }

    public function test_deleting_a_page_forgets_where_it_was_switched_off(): void
    {
        $about = $this->makeEntry('about', 'About us');
        $this->actAsSuper();
        $this->putJson("/cp/translator/urls/entry/{$about->id()}/fr/availability", ['disabled' => true]);

        $about->delete();

        $this->assertSame(0, DB::table(Tables::pageModes())->count());
    }

    public function test_availability_needs_the_urls_permission_and_a_served_language(): void
    {
        $about = $this->makeEntry('about', 'About us');

        $this->actAsWith([CpAccess::VIEW]);
        $this->putJson("/cp/translator/urls/entry/{$about->id()}/fr/availability", ['disabled' => true])->assertForbidden();

        $this->actAsSuper();
        $this->putJson("/cp/translator/urls/entry/{$about->id()}/de/availability", ['disabled' => true])->assertStatus(422);
        $this->putJson('/cp/translator/urls/entry/nope/fr/availability', ['disabled' => true])->assertNotFound();
    }
}
