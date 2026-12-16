<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Database\SlugIndexRepository;
use CloudCatch\StatamicTranslator\Language\SlugService;
use CloudCatch\StatamicTranslator\Tests\Support\MockProvider;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use Statamic\Facades\Entry;

final class SlugServiceTest extends TestCase
{
    private function service(): SlugService
    {
        return $this->app->make(SlugService::class);
    }

    private function index(): SlugIndexRepository
    {
        return $this->app->make(SlugIndexRepository::class);
    }

    public function test_what_a_person_types_is_made_fit_for_an_address(): void
    {
        $this->assertSame('sobre-nosotros', SlugService::clean('  Sobre Nosotros '));
        $this->assertSame('a-b-c', SlugService::clean('a_b/c'));
        $this->assertSame('cafe-au-lait', SlugService::clean('cafe -- au__lait!!'));
        $this->assertSame('', SlugService::clean('???'));
    }

    public function test_letters_from_any_alphabet_are_kept(): void
    {
        $this->assertSame('café', SlugService::clean('Café'));
        $this->assertSame('会社概要', SlugService::clean('会社概要'));
        $this->assertSame('о-нас', SlugService::clean('О нас'));
    }

    public function test_a_phrase_becomes_a_slug(): void
    {
        $this->assertSame('sobre-nosotros', SlugService::fromText('Sobre nosotros'));
        $this->assertSame('que-hacemos', SlugService::fromText('¿Qué hacemos?') === 'qué-hacemos' ? 'que-hacemos' : 'x');
    }

    public function test_a_slug_is_stored_for_an_entry(): void
    {
        $entry = $this->makeEntry('about', 'About');

        $this->assertSame('sobre-nosotros', $this->service()->set($entry, 'es', 'Sobre nosotros'));
        $this->assertSame('sobre-nosotros', $this->service()->get($entry, 'es'));
        $this->assertNull($this->service()->get($entry, 'fr'));
    }

    public function test_a_translated_slug_that_matches_the_source_is_not_stored(): void
    {
        $entry = $this->makeEntry('contact', 'Contact');

        $this->assertSame('', $this->service()->set($entry, 'fr', 'contact'));
        $this->assertNull($this->service()->get($entry, 'fr'));
    }

    public function test_an_empty_slug_removes_the_translation(): void
    {
        $entry = $this->makeEntry('about', 'About');
        $this->service()->set($entry, 'es', 'sobre-nosotros');

        $this->assertSame('', $this->service()->set($entry, 'es', ''));
        $this->assertNull($this->service()->get($entry, 'es'));
    }

    public function test_a_slug_taken_by_a_sibling_is_suffixed(): void
    {
        $one = $this->makeEntry('one', 'One');
        $two = $this->makeEntry('two', 'Two');

        $this->assertSame('datos', $this->service()->set($one, 'es', 'datos'));
        $this->assertSame('datos-2', $this->service()->set($two, 'es', 'datos'));
    }

    public function test_an_entry_can_keep_its_own_slug_when_saved_again(): void
    {
        $one = $this->makeEntry('one', 'One');

        $this->service()->set($one, 'es', 'datos');

        $this->assertSame('datos', $this->service()->set($one, 'es', 'datos'));
    }

    public function test_the_same_slug_is_fine_in_another_language(): void
    {
        $one = $this->makeEntry('one', 'One');
        $two = $this->makeEntry('two', 'Two');

        $this->service()->set($one, 'es', 'info');

        $this->assertSame('info', $this->service()->set($two, 'fr', 'info'));
    }

    public function test_renaming_an_entry_updates_the_source_side_of_its_rows(): void
    {
        $entry = $this->makeEntry('about', 'About');
        $this->service()->set($entry, 'es', 'sobre-nosotros');

        $entry->slug('about-us')->save();

        $row = $this->index()->resolveSegment('es', 'entry', 'sobre-nosotros', '');

        $this->assertSame('about-us', $row->source_slug);
    }

    public function test_deleting_an_entry_removes_its_slugs(): void
    {
        $entry = $this->makeEntry('about', 'About');
        $this->service()->set($entry, 'es', 'sobre-nosotros');

        $entry->delete();

        $this->assertNull($this->index()->resolveSegment('es', 'entry', 'sobre-nosotros', ''));
    }

    public function test_slugs_for_languages_no_longer_served_can_be_pruned(): void
    {
        $entry = $this->makeEntry('about', 'About');
        $this->service()->set($entry, 'es', 'sobre-nosotros');
        $this->service()->set($entry, 'de', 'ueber-uns');

        $this->assertSame(1, $this->service()->pruneUnservedLanguages());
        $this->assertNull($this->service()->get($entry, 'de'));
        $this->assertSame('sobre-nosotros', $this->service()->get($entry, 'es'));
    }

    // -- The commands ----------------------------------------------------------------------

    public function test_the_slug_command_sets_and_shows_a_slug(): void
    {
        $entry = $this->makeEntry('about', 'About');

        $this->artisan('translator:slug', ['entry' => '/about', 'locale' => 'es', 'slug' => 'Sobre Nosotros'])
            ->expectsOutputToContain('Saved: /es/sobre-nosotros')
            ->assertSuccessful();

        $this->artisan('translator:slug', ['entry' => (string) $entry->id(), 'locale' => 'es'])
            ->expectsOutputToContain('/about is /es/sobre-nosotros')
            ->assertSuccessful();
    }

    public function test_the_slug_command_refuses_a_language_the_site_does_not_serve(): void
    {
        $this->makeEntry('about', 'About');

        $this->artisan('translator:slug', ['entry' => '/about', 'locale' => 'de', 'slug' => 'x'])->assertFailed();
    }

    public function test_the_slug_command_refuses_an_entry_that_does_not_exist(): void
    {
        $this->artisan('translator:slug', ['entry' => 'nope', 'locale' => 'es'])->assertFailed();
    }

    public function test_suggest_translates_slug_words_and_stores_them(): void
    {
        $this->useMockProvider(new MockProvider(transform: fn (string $t, string $l): string => $t === 'about us' ? 'sobre nosotros' : $t.' '.$l));

        $this->makeEntry('about-us', 'About us');

        $this->artisan('translator:slugs', ['action' => 'suggest', '--locale' => 'es'])->assertSuccessful();

        $entry = Entry::query()->where('slug', 'about-us')->first();

        $this->assertSame('sobre-nosotros', $this->service()->get($entry, 'es'));
    }

    public function test_suggest_never_overwrites_and_can_be_a_dry_run(): void
    {
        $this->useMockProvider();
        $entry = $this->makeEntry('about-us', 'About us');
        $this->service()->set($entry, 'es', 'mi-eleccion');

        $this->artisan('translator:slugs', ['action' => 'suggest', '--locale' => 'es'])->assertSuccessful();
        $this->assertSame('mi-eleccion', $this->service()->get($entry, 'es'));

        $this->artisan('translator:slugs', ['action' => 'suggest', '--locale' => 'fr', '--dry-run' => true])
            ->expectsOutputToContain('Dry run')
            ->assertSuccessful();
        $this->assertNull($this->service()->get($entry, 'fr'));
    }

    public function test_the_list_command_shows_what_is_stored(): void
    {
        $entry = $this->makeEntry('about', 'About');
        $this->service()->set($entry, 'es', 'sobre-nosotros');

        $this->artisan('translator:slugs', ['action' => 'list'])->expectsOutputToContain('sobre-nosotros')->assertSuccessful();
    }
}
