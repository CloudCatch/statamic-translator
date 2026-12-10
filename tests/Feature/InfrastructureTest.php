<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use Illuminate\Support\Facades\DB;
use CloudCatch\StatamicTranslator\Cache\TranslationCache;
use CloudCatch\StatamicTranslator\Database\SegmentRepository;
use CloudCatch\StatamicTranslator\Database\Tables;
use CloudCatch\StatamicTranslator\Database\TranslationRepository;
use CloudCatch\StatamicTranslator\Dto\TranslationStatus;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Providers\SpendGuard;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\UsageTracker;
use CloudCatch\StatamicTranslator\Tests\TestCase;

final class InfrastructureTest extends TestCase
{
    private function segment(string $source = 'Hello', string $hash = 'h1'): int
    {
        return $this->app->make(SegmentRepository::class)
            ->upsertMany('en', [$hash => ['source' => $source, 'normalized' => $source, 'context' => '']])[$hash];
    }

    // ---- translation repository -------------------------------------------------------------

    public function test_a_machine_translation_is_stored_and_read_back_by_hash(): void
    {
        $id   = $this->segment();
        $repo = $this->app->make(TranslationRepository::class);

        $repo->saveAutomaticMany('es', [$id => ['text' => 'Hola', 'provider' => 'deepl', 'model' => 'm', 'source_hash' => 'h1']]);

        $row = $repo->getEffectiveMap('es', ['h1'])['h1'];

        $this->assertSame('Hola', $row->effective());
        $this->assertSame(TranslationStatus::Translated, $row->status);
        $this->assertSame('deepl', $row->provider);
        $this->assertSame([], $repo->getEffectiveMap('fr', ['h1']));
    }

    public function test_machine_output_never_replaces_a_manual_translation(): void
    {
        $id   = $this->segment();
        $repo = $this->app->make(TranslationRepository::class);

        $repo->saveAutomaticMany('es', [$id => ['text' => 'Hola', 'provider' => 'deepl', 'model' => '', 'source_hash' => 'h1']]);
        $row = $repo->find($id, 'es');
        $repo->saveManual($row->id, 'Buenas');

        $repo->saveAutomaticMany('es', [$id => ['text' => 'Hola de nuevo', 'provider' => 'deepl', 'model' => '', 'source_hash' => 'h1']]);

        $row = $repo->find($id, 'es');

        $this->assertSame('Buenas', $row->effective());
        $this->assertSame('Hola', $row->automatic_translation);
        $this->assertTrue($row->is_locked);
        $this->assertSame(TranslationStatus::Manual, $row->status);
    }

    public function test_reverting_returns_to_the_machine_translation(): void
    {
        $id   = $this->segment();
        $repo = $this->app->make(TranslationRepository::class);

        $repo->saveAutomaticMany('es', [$id => ['text' => 'Hola', 'provider' => 'deepl', 'model' => '', 'source_hash' => 'h1']]);
        $repo->saveManual($repo->find($id, 'es')->id, 'Buenas');
        $repo->revertToAutomatic($repo->find($id, 'es')->id);

        $row = $repo->find($id, 'es');

        $this->assertSame('Hola', $row->effective());
        $this->assertFalse($row->is_locked);
    }

    public function test_a_failure_marker_never_overwrites_existing_work(): void
    {
        $id   = $this->segment();
        $repo = $this->app->make(TranslationRepository::class);

        $repo->saveAutomaticMany('es', [$id => ['text' => 'Hola', 'provider' => 'deepl', 'model' => '', 'source_hash' => 'h1']]);
        $repo->markFailedMany('es', [$id => 'h1']);

        $this->assertSame(TranslationStatus::Translated, $repo->find($id, 'es')->status);

        $other = $this->segment('Bye', 'h2');
        $repo->markFailedMany('es', [$other => 'h2']);

        $this->assertSame(TranslationStatus::Failed, $repo->find($other, 'es')->status);
        $this->assertNull($repo->find($other, 'es')->effective());
    }

    public function test_counts_by_status(): void
    {
        $repo = $this->app->make(TranslationRepository::class);
        $repo->saveAutomaticMany('es', [
            $this->segment('A', 'a') => ['text' => 'A!', 'provider' => 'p', 'model' => '', 'source_hash' => 'a'],
            $this->segment('B', 'b') => ['text' => 'B!', 'provider' => 'p', 'model' => '', 'source_hash' => 'b'],
        ]);
        $repo->markFailedMany('es', [$this->segment('C', 'c') => 'c']);

        $this->assertEqualsCanonicalizing(['translated' => 2, 'failed' => 1], $repo->countByStatus());
        $this->assertSame(2, $repo->countByStatus()['translated']);
    }

    public function test_deleting_a_segment_removes_its_translations(): void
    {
        $id   = $this->segment();
        $repo = $this->app->make(TranslationRepository::class);
        $repo->saveAutomaticMany('es', [$id => ['text' => 'Hola', 'provider' => 'p', 'model' => '', 'source_hash' => 'h1']]);

        $this->app->make(SegmentRepository::class)->delete($id);

        $this->assertSame(0, DB::table(Tables::translations())->count());
    }

    public function test_the_same_text_in_two_contexts_is_two_segments(): void
    {
        $segments = $this->app->make(SegmentRepository::class);

        $a = $segments->upsertMany('en', ['x' => ['source' => 'Post', 'normalized' => 'Post', 'context' => 'noun']]);
        $b = $segments->upsertMany('en', ['y' => ['source' => 'Post', 'normalized' => 'Post', 'context' => 'verb']]);

        $this->assertNotSame($a['x'], $b['y']);
    }

    // ---- cache ------------------------------------------------------------------------------

    public function test_the_cache_distinguishes_a_hit_a_miss_and_the_unknown(): void
    {
        $cache = $this->app->make(TranslationCache::class);
        $cache->put('es', 'hit', 'Hola');
        $cache->putMiss('es', 'miss');

        $result = $cache->getMany('es', ['hit', 'miss', 'unknown']);

        $this->assertSame(['hit' => 'Hola'], $result['hits']);
        $this->assertSame(['miss'], $result['misses']);
        $this->assertSame(['unknown'], $result['unknown']);
    }

    public function test_languages_do_not_share_cache_entries(): void
    {
        $cache = $this->app->make(TranslationCache::class);
        $cache->put('es', 'h', 'Hola');

        $this->assertSame(['h'], $cache->getMany('fr', ['h'])['unknown']);
    }

    public function test_flushing_makes_every_entry_unreachable(): void
    {
        $cache = $this->app->make(TranslationCache::class);
        $cache->put('es', 'h', 'Hola');
        $cache->flush();

        $this->assertSame(['h'], $cache->getMany('es', ['h'])['unknown']);
    }

    public function test_a_second_lookup_in_one_request_does_not_touch_the_store(): void
    {
        $cache = $this->app->make(TranslationCache::class);
        $cache->put('es', 'h', 'Hola');
        $cache->flushRequestCache();

        $first  = $cache->getMany('es', ['h']);
        $second = $cache->getMany('es', ['h']);

        $this->assertSame(1, $first['object_hits']);
        $this->assertSame(0, $first['request_hits']);
        $this->assertSame(0, $second['object_hits']);
        $this->assertSame(1, $second['request_hits']);
    }

    // ---- spend guard ------------------------------------------------------------------------

    public function test_a_non_production_environment_never_spends(): void
    {
        $this->app['config']->set('translator.allow_provider_outside_production', false);
        $this->app['config']->set('app.env', 'local');
        $this->app->detectEnvironment(fn () => 'local');

        $guard = new SpendGuard(new LanguageConfigRepository(), new UsageTracker());

        $this->assertSame(SpendGuard::REASON_ENVIRONMENT, $guard->reason());
    }

    public function test_the_environment_can_be_opted_in(): void
    {
        $this->app->detectEnvironment(fn () => 'local');
        $this->app['config']->set('translator.allow_provider_outside_production', true);

        $this->assertNull((new SpendGuard(new LanguageConfigRepository(), new UsageTracker()))->reason());
    }

    public function test_the_monthly_ceiling_pauses_spending_and_warns_first(): void
    {
        $this->app['config']->set('translator.monthly_character_limit', 1000);
        $usage = new UsageTracker();
        $guard = new SpendGuard(new LanguageConfigRepository(), $usage);

        $this->assertNull($guard->reason());

        $usage->record(['provider' => 'deepl', 'characters' => 850, 'segments' => 5, 'requests' => 1]);
        $this->assertTrue($guard->isWarning());
        $this->assertNull($guard->reason());
        $this->assertSame(85, $guard->percent());

        $usage->record(['provider' => 'google-translate', 'characters' => 150, 'segments' => 2, 'requests' => 1]);
        $this->assertTrue($guard->isExhausted());
        $this->assertSame(SpendGuard::REASON_BUDGET, $guard->reason());
    }

    public function test_no_limit_means_no_ceiling(): void
    {
        $usage = new UsageTracker();
        $usage->record(['provider' => 'deepl', 'characters' => 9_999_999]);

        $this->assertNull((new SpendGuard(new LanguageConfigRepository(), $usage))->reason());
    }

    public function test_usage_accumulates_per_provider_and_month(): void
    {
        $usage = new UsageTracker();
        $usage->record(['provider' => 'deepl', 'characters' => 10, 'segments' => 1, 'requests' => 1]);
        $usage->record(['provider' => 'deepl', 'characters' => 5, 'segments' => 1, 'requests' => 1]);

        $this->assertSame(['characters' => 15, 'segments' => 2, 'requests' => 2], $usage->month()['deepl']);
        $this->assertSame(15, $usage->characters());
    }

    public function test_a_filter_can_raise_the_limit(): void
    {
        $this->app['config']->set('translator.monthly_character_limit', 10);
        Hooks::addFilter('translator_monthly_character_limit', fn () => 5000);

        $usage = new UsageTracker();
        $usage->record(['provider' => 'deepl', 'characters' => 100]);

        $this->assertNull((new SpendGuard(new LanguageConfigRepository(), $usage))->reason());
    }
}
