<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Routing\LocaleSlugs;
use PHPUnit\Framework\TestCase;

/**
 * @covers \CloudCatch\StatamicTranslator\Routing\LocaleSlugs
 */
final class LocaleSlugsTest extends TestCase
{
    public function test_a_language_without_a_slug_is_served_from_its_code(): void
    {
        $slugs = new LocaleSlugs(['es', 'fr']);

        $this->assertSame('es', $slugs->slug('es'));
        $this->assertSame('es', $slugs->locale('es'));
        $this->assertSame([], $slugs->customised());
    }

    public function test_a_chosen_slug_replaces_the_code_in_both_directions(): void
    {
        $slugs = new LocaleSlugs(['es', 'fr'], ['es' => 'espanol']);

        $this->assertSame('espanol', $slugs->slug('es'));
        $this->assertSame('es', $slugs->locale('espanol'));
        $this->assertSame(['es' => 'espanol'], $slugs->customised());

        // Its neighbour is untouched.
        $this->assertSame('fr', $slugs->slug('fr'));
        $this->assertSame('fr', $slugs->locale('fr'));
    }

    public function test_the_code_stops_resolving_once_a_slug_replaces_it(): void
    {
        // Otherwise the language would answer on two URLs and split its own ranking.
        $slugs = new LocaleSlugs(['es'], ['es' => 'espanol']);

        $this->assertSame('', $slugs->locale('es'));
    }

    public function test_a_replaced_code_is_reported_as_renamed_so_it_can_redirect(): void
    {
        $slugs = new LocaleSlugs(['es', 'fr'], ['es' => 'espanol']);

        $this->assertSame('es', $slugs->renamed('es'));

        // A live slug, a language that never moved, and an ordinary page are not.
        $this->assertSame('', $slugs->renamed('espanol'));
        $this->assertSame('', $slugs->renamed('fr'));
        $this->assertSame('', $slugs->renamed('about'));
    }

    public function test_an_unknown_segment_resolves_to_nothing(): void
    {
        $slugs = new LocaleSlugs(['es']);

        $this->assertSame('', $slugs->locale('about'));
        $this->assertSame('', $slugs->locale(''));
    }

    public function test_a_slug_equal_to_its_own_code_is_not_treated_as_custom(): void
    {
        $slugs = new LocaleSlugs(['es'], ['es' => 'es']);

        $this->assertSame([], $slugs->customised());
        $this->assertSame('es', $slugs->locale('es'));
        $this->assertSame('', $slugs->renamed('es'));
    }

    public function test_two_languages_cannot_end_up_sharing_one_segment(): void
    {
        // Saving this is refused, but a hand-edited option must still route somewhere
        // rather than having array order decide who owns the URL.
        $slugs = new LocaleSlugs(
            ['es', 'fr'],
            [
                'es' => 'latin',
                'fr' => 'latin',
            ]
        );

        $this->assertSame('es', $slugs->locale('latin'));
        $this->assertSame('fr', $slugs->slug('fr'));
        $this->assertSame('fr', $slugs->locale('fr'));
    }

    public function test_a_slug_claiming_another_languages_code_is_ignored(): void
    {
        $slugs = new LocaleSlugs(['es', 'fr'], ['es' => 'fr']);

        // Honouring this would point every French link at Spanish and leave French
        // with no address, so the slug loses and both keep their codes.
        $this->assertSame('fr', $slugs->slug('fr'));
        $this->assertSame('fr', $slugs->locale('fr'));
        $this->assertSame('es', $slugs->slug('es'));
        $this->assertSame('es', $slugs->locale('es'));
    }

    public function test_sanitize_reduces_input_to_one_path_segment(): void
    {
        $this->assertSame('espanol', LocaleSlugs::sanitize('  Espanol '));
        $this->assertSame('latin-america', LocaleSlugs::sanitize('Latin America'));
        $this->assertSame('a-b', LocaleSlugs::sanitize('/a/b/'));
        $this->assertSame('br', LocaleSlugs::sanitize('--br--'));
        $this->assertSame('', LocaleSlugs::sanitize('///'));
    }

    public function test_a_valid_slug_is_one_that_survives_sanitizing_untouched(): void
    {
        $this->assertTrue(LocaleSlugs::isValid('espanol'));
        $this->assertTrue(LocaleSlugs::isValid('pt-br'));
        $this->assertTrue(LocaleSlugs::isValid('es419'));

        $this->assertFalse(LocaleSlugs::isValid(''));
        $this->assertFalse(LocaleSlugs::isValid('Espanol'));
        $this->assertFalse(LocaleSlugs::isValid('es panol'));
        $this->assertFalse(LocaleSlugs::isValid('es/panol'));
        $this->assertFalse(LocaleSlugs::isValid('-es'));
    }

    public function test_segments_wordpress_needs_are_refused(): void
    {
        foreach (['wp-admin', 'wp-json', 'feed', 'page', 'author'] as $slug) {
            $this->assertTrue(LocaleSlugs::isReserved($slug), "$slug should be reserved.");
            $this->assertFalse(LocaleSlugs::isValid($slug));
        }

        $this->assertFalse(LocaleSlugs::isReserved('espanol'));
    }
}
