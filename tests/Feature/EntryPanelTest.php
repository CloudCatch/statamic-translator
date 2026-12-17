<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Database\PageModeRepository;
use CloudCatch\StatamicTranslator\Multisite\EntryTranslator;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/**
 * The panel on an entry's edit screen: choosing how each language handles the page.
 */
final class EntryPanelTest extends TestCase
{
    private \Statamic\Contracts\Entries\Entry $about;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useMockProvider();

        Site::setSites([
            'en' => ['name' => 'English', 'locale' => 'en_US', 'url' => '/'],
            'es' => ['name' => 'Spanish', 'locale' => 'es_ES', 'url' => '/es'],
        ]);

        Collection::make('pages')->routes(['en' => '/{slug}', 'es' => '/{slug}'])->sites(['en', 'es'])->save();

        $this->about = Entry::make()->collection('pages')->locale('en')->slug('about')->data(['title' => 'About us'])->published(true);
        $this->about->save();

        Options::set(['source' => 'en', 'enabled' => ['es', 'fr']]);
        $this->actAsSuper();
    }

    private function url(string $path = '', ?string $id = null): string
    {
        return '/cp/translator/entries/'.($id ?? $this->about->id()).$path;
    }

    public function test_it_describes_each_language(): void
    {
        $state = $this->getJson($this->url())->assertOk()->json();

        $this->assertTrue($state['isRoot']);
        $this->assertSame(['es', 'fr'], array_column($state['languages'], 'code'));
        $this->assertTrue($state['languages'][0]['canHandwrite']);
        $this->assertFalse($state['languages'][1]['canHandwrite']);
        $this->assertSame('auto', $state['languages'][0]['mode']);
        $this->assertNull($state['languages'][0]['localization']);
    }

    public function test_a_mode_is_saved_against_the_original(): void
    {
        $this->putJson($this->url('/mode'), ['locale' => 'fr', 'mode' => 'source'])->assertOk();

        $this->assertSame('source', app(PageModeRepository::class)->modeFor('entry', (string) $this->about->id(), 'fr'));

        $this->putJson($this->url('/mode'), ['locale' => 'fr', 'mode' => 'auto'])->assertOk();

        $this->assertSame('auto', app(PageModeRepository::class)->modeFor('entry', (string) $this->about->id(), 'fr'));
    }

    public function test_a_language_without_a_site_cannot_be_written_by_hand(): void
    {
        $this->putJson($this->url('/mode'), ['locale' => 'fr', 'mode' => 'custom'])->assertStatus(422);
    }

    public function test_an_unknown_mode_or_language_is_refused(): void
    {
        $this->putJson($this->url('/mode'), ['locale' => 'es', 'mode' => 'nonsense'])->assertStatus(422);
        $this->putJson($this->url('/mode'), ['locale' => 'de', 'mode' => 'source'])->assertStatus(422);
    }

    public function test_copying_creates_the_version_and_returns_where_to_edit_it(): void
    {
        $response = $this->postJson($this->url('/copy'), ['locale' => 'es'])->assertOk();

        $local = $this->about->in('es');

        $this->assertNotNull($local);
        $this->assertSame($local->editUrl(), $response->json('editUrl'));
        $this->assertSame($local->id(), $response->json('languages.0.localization.id'));
    }

    public function test_a_localization_is_translated_from_the_original(): void
    {
        $local = app(EntryTranslator::class)->copy($this->about, 'es');

        $state = $this->getJson($this->url('', $local->id()))->assertOk()->json();
        $this->assertFalse($state['isRoot']);
        $this->assertSame('es', $state['current']);

        $this->postJson($this->url('/translate', $local->id()))->assertOk();

        $this->assertSame('[es] About us', Entry::find($local->id())->get('title'));
        $this->assertSame('About us', Entry::find($this->about->id())->get('title'));
    }

    public function test_the_original_cannot_be_translated_onto_itself(): void
    {
        $this->postJson($this->url('/translate'))->assertStatus(422);
    }

    public function test_someone_who_may_not_edit_is_refused(): void
    {
        $this->actAsWith([]);

        $this->putJson($this->url('/mode'), ['locale' => 'es', 'mode' => 'source'])->assertForbidden();
    }

    private function draftSpanish(): \Statamic\Contracts\Entries\Entry
    {
        $es = $this->about->makeLocalization('es')->published(false);
        $es->save();

        return $es;
    }

    public function test_someone_who_may_edit_but_not_publish_cannot_put_a_version_live(): void
    {
        $es = $this->draftSpanish();
        $this->actAsWith(['access en site', 'access es site', 'view pages entries', 'edit pages entries']);

        $this->putJson($this->url('/mode', $es->id()), ['locale' => 'es', 'mode' => 'custom', 'publish' => true])->assertForbidden();

        $this->assertFalse(Entry::find($es->id())->published());
        $this->assertNotSame('custom', app(PageModeRepository::class)->modeFor('entry', (string) $this->about->id(), 'es'));
    }

    public function test_an_editor_can_still_choose_the_version_as_a_draft(): void
    {
        $es = $this->draftSpanish();
        $this->actAsWith(['access en site', 'access es site', 'view pages entries', 'edit pages entries']);

        $this->putJson($this->url('/mode', $es->id()), ['locale' => 'es', 'mode' => 'custom'])->assertOk()->assertJsonPath('canPublish', false);

        $this->assertFalse(Entry::find($es->id())->published());
    }

    public function test_someone_who_may_publish_puts_the_version_live(): void
    {
        $es = $this->draftSpanish();
        $this->actAsWith(['access en site', 'access es site', 'view pages entries', 'edit pages entries', 'publish pages entries']);

        $this->putJson($this->url('/mode', $es->id()), ['locale' => 'es', 'mode' => 'custom', 'publish' => true])->assertOk()->assertJsonPath('canPublish', true);

        $this->assertTrue(Entry::find($es->id())->published());
    }
}
