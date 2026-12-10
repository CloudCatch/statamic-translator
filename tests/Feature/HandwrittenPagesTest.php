<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Database\PageModeRepository;
use CloudCatch\StatamicTranslator\Multisite\EntryTranslator;
use CloudCatch\StatamicTranslator\Routing\Router;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Site;

/**
 * A page written by hand for a language, next to the automatic translation of every other page.
 */
final class HandwrittenPagesTest extends TestCase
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
    }

    private function localize(bool $published = true): \Statamic\Contracts\Entries\Entry
    {
        $local = $this->about->makeLocalization('es')->slug('sobre')->data(['title' => 'Sobre nosotros'])->published($published);
        $local->save();

        return $local;
    }

    private function mode(string $mode): void
    {
        app(PageModeRepository::class)->setMode('entry', (string) $this->about->id(), 'es', $mode);
    }

    public function test_switching_a_page_back_on_leaves_a_hand_written_mode_alone(): void
    {
        $modes = app(PageModeRepository::class);
        $id    = (string) $this->about->id();

        $this->mode(PageModeRepository::CUSTOM);
        $modes->set('entry', $id, 'es', false);
        $this->assertSame(PageModeRepository::CUSTOM, $modes->modeFor('entry', $id, 'es'));

        $modes->set('entry', $id, 'es', true);
        $this->assertSame(PageModeRepository::DISABLED, $modes->modeFor('entry', $id, 'es'));

        $modes->set('entry', $id, 'es', false);
        $this->assertSame(PageModeRepository::AUTO, $modes->modeFor('entry', $id, 'es'));
    }

    public function test_a_version_in_another_language_is_not_warmed_as_source_text(): void
    {
        $local = $this->localize();

        $this->assertTrue(\CloudCatch\StatamicTranslator\Queue\PageWarmer::warmable($this->about));
        $this->assertFalse(\CloudCatch\StatamicTranslator\Queue\PageWarmer::warmable($local));
    }

    public function test_an_automatic_page_is_translated(): void
    {
        $this->localize();

        $this->get('/es/about')->assertOk()->assertSee('[es] About us', false);
    }

    public function test_a_custom_page_is_served_as_written(): void
    {
        $this->localize();
        $this->mode(PageModeRepository::CUSTOM);

        $this->get('/es/sobre')->assertOk()->assertSee('Sobre nosotros', false)->assertDontSee('[es]', false);
    }

    public function test_a_custom_page_declares_its_language(): void
    {
        $this->localize();
        $this->mode(PageModeRepository::CUSTOM);

        $html = $this->get('/es/sobre')->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<html[^>]*lang="es/', $html);
        $this->assertStringContainsString('hreflang="en"', $html);
        $this->assertStringContainsString('http://localhost/es/sobre', $html);
    }

    public function test_the_source_address_under_the_prefix_leads_to_the_written_page(): void
    {
        $this->localize();
        $this->mode(PageModeRepository::CUSTOM);

        $this->get('/es/about')->assertRedirect('http://localhost/es/sobre');
    }

    public function test_an_unpublished_copy_is_not_served(): void
    {
        $this->localize(false);
        $this->mode(PageModeRepository::CUSTOM);

        $this->get('/es/about')->assertOk()->assertSee('[es] About us', false);
    }

    public function test_links_to_the_page_lead_to_its_own_address(): void
    {
        $this->localize();
        $this->mode(PageModeRepository::CUSTOM);

        $this->assertSame('http://localhost/es/sobre', app(Router::class)->translatedUrl('http://localhost/about', 'es'));
        $this->assertSame('http://localhost/es/sobre?a=1', app(Router::class)->translatedUrl('http://localhost/about?a=1', 'es'));
        $this->assertSame('http://localhost/fr/about', app(Router::class)->translatedUrl('http://localhost/about', 'fr'));
    }

    public function test_the_other_languages_still_translate_a_custom_page(): void
    {
        $this->localize();
        $this->mode(PageModeRepository::CUSTOM);

        $this->get('/fr/about')->assertOk()->assertSee('[fr] About us', false);
    }

    public function test_a_page_left_as_written_stays_in_the_source_text(): void
    {
        $this->mode(PageModeRepository::SOURCE);

        $this->get('/es/about')->assertOk()->assertSee('About us', false)->assertDontSee('[es]', false);
    }

    public function test_copying_makes_an_unpublished_localization_with_the_content(): void
    {
        $this->about->set('subtitle', 'Hello')->save();

        $copy = app(EntryTranslator::class)->copy($this->about, 'es');

        $this->assertSame('es', $copy->locale());
        $this->assertFalse($copy->published());
        $this->assertSame('About us', $copy->get('title'));
        $this->assertSame('Hello', $copy->get('subtitle'));
        $this->assertSame($copy->id(), app(EntryTranslator::class)->copy($this->about, 'es')->id());
    }

    public function test_translating_fills_the_prose_fields(): void
    {
        $this->about->set('subtitle', 'Hello there')->set('kind', 'landing')->save();
        $copy = app(EntryTranslator::class)->copy($this->about, 'es');

        $result = app(EntryTranslator::class)->translate($copy, 'es');

        $copy = Entry::find($copy->id());
        $this->assertSame('[es] About us', $copy->get('title'));
        $this->assertGreaterThan(0, $result['strings']);
    }

    private function hybridPage(): void
    {
        $this->about->set('template', 'hybrid')->save();
        $this->about->in('es')->set('template', 'hybrid')->save();
        $this->mode(PageModeRepository::CUSTOM);
    }

    public function test_marked_template_text_is_translated_on_a_hand_written_page(): void
    {
        $this->localize();
        $this->hybridPage();

        $html = $this->get('/es/sobre')->assertOk()->getContent();

        $this->assertStringContainsString('Sobre nosotros', $html);
        $this->assertStringContainsString('[es] Read our guide today.', $html);
        $this->assertStringContainsString('Fixed footer text.', $html);
        $this->assertStringNotContainsString('[es] Fixed', $html);
        $this->assertStringNotContainsString('translator:auto', $html);
    }

    public function test_the_marks_do_nothing_on_an_automatic_page(): void
    {
        $this->localize();
        $this->hybridPage();
        $this->mode(PageModeRepository::AUTO);

        $html = $this->get('/es/about')->assertOk()->getContent();

        $this->assertStringContainsString('[es] Read our guide today.', $html);
        $this->assertStringContainsString('[es] Fixed footer text.', $html);
        $this->assertStringNotContainsString('translator:auto', $html);
    }

    public function test_the_marks_leave_the_source_language_alone(): void
    {
        $this->localize();
        $this->hybridPage();

        $html = $this->get('/about')->assertOk()->getContent();

        $this->assertStringContainsString('Read our guide today.', $html);
        $this->assertStringNotContainsString('[es]', $html);
        $this->assertStringNotContainsString('translator:auto', $html);
    }
}
