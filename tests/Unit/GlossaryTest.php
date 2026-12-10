<?php
declare( strict_types=1 );

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Language\Glossary;
use PHPUnit\Framework\TestCase;

/**
 * The glossary says one thing per term per language, and only about terms.
 *
 * @covers \CloudCatch\StatamicTranslator\Language\Glossary
 */
final class GlossaryTest extends TestCase {

	/**
	 * A rule as the settings screen submits one.
	 *
	 * @param string $term        Term.
	 * @param string $locale      Locale, or '' for all.
	 * @param string $translation Translation, or '' to keep as written.
	 * @return array{term:string, locale:string, translation:string}
	 */
	private function rule( string $term, string $locale = '', string $translation = '' ): array {
		return array(
			'term'        => $term,
			'locale'      => $locale,
			'translation' => $translation,
		);
	}

	public function test_only_rules_for_languages_the_site_serves_survive(): void {
		$clean = Glossary::sanitize(
			array(
				$this->rule( 'Acme Cloud', 'de', 'Acme Cloud' ),
				$this->rule( 'Acme Cloud', 'es', 'Nube Acme' ),
				$this->rule( 'Acme Cloud', '', 'Acme Cloud' ),
			),
			array( 'de' )
		);

		$this->assertSame(
			array(
				$this->rule( 'Acme Cloud', 'de', 'Acme Cloud' ),
				$this->rule( 'Acme Cloud', '', 'Acme Cloud' ),
			),
			$clean
		);
	}

	public function test_a_term_longer_than_a_phrase_is_refused(): void {
		$clean = Glossary::sanitize(
			array(
				$this->rule( 'one two three four five' ),
				$this->rule( 'one two three four five six' ),
			),
			array( 'de' )
		);

		$this->assertCount( 1, $clean );
		$this->assertSame( 'one two three four five', $clean[0]['term'] );
	}

	public function test_whitespace_that_would_break_a_dictionary_file_is_collapsed(): void {
		$clean = Glossary::sanitize(
			array( $this->rule( "  Acme\tCloud \n", 'DE', "Acme\nWolke  " ) ),
			array( 'de' )
		);

		$this->assertSame( array( $this->rule( 'Acme Cloud', 'de', 'Acme Wolke' ) ), $clean );
	}

	public function test_the_same_term_for_the_same_language_is_kept_once(): void {
		$clean = Glossary::sanitize(
			array(
				$this->rule( 'Acme', 'de', 'Acme GmbH' ),
				$this->rule( 'acme', 'de', 'Acme AG' ),
				$this->rule( 'Acme', 'fr', 'Acme SA' ),
			),
			array( 'de', 'fr' )
		);

		$this->assertSame(
			array(
				$this->rule( 'Acme', 'de', 'Acme GmbH' ),
				$this->rule( 'Acme', 'fr', 'Acme SA' ),
			),
			$clean
		);
	}

	public function test_empty_and_malformed_rules_are_dropped(): void {
		$clean = Glossary::sanitize(
			array( $this->rule( '' ), 'Acme', null, array( 'locale' => 'de' ) ),
			array( 'de' )
		);

		$this->assertSame( array(), $clean );
	}

	public function test_a_rule_for_the_language_outranks_one_for_every_language(): void {
		$rules = array(
			$this->rule( 'Cloud', '', 'Cloud' ),
			$this->rule( 'Cloud', 'fr', 'Nuage' ),
			$this->rule( 'Dashboard', 'de', 'Übersicht' ),
		);

		$this->assertSame(
			array(
				'Cloud' => 'Nuage',
			),
			Glossary::entriesFor( $rules, 'fr' )
		);
		$this->assertSame(
			array(
				'Dashboard' => 'Übersicht',
				'Cloud'     => 'Cloud',
			),
			Glossary::entriesFor( $rules, 'de_DE' )
		);
	}

	public function test_a_rule_with_no_translation_keeps_the_term_as_written(): void {
		$rules = array(
			$this->rule( 'Acme', '' ),
			$this->rule( 'Cloud', 'de', 'Wolke' ),
			$this->rule( 'Cloud', 'fr' ),
		);

		$this->assertSame( array( 'Acme' ), Glossary::keptFor( $rules, 'de' ) );
		$this->assertEqualsCanonicalizing( array( 'Acme', 'Cloud' ), Glossary::keptFor( $rules, 'fr' ) );
	}

	public function test_only_terms_whose_effect_changed_are_reported_and_only_where(): void {
		$before = array(
			$this->rule( 'Cloud', '', 'Cloud' ),
			$this->rule( 'Dashboard', 'de', 'Übersicht' ),
			$this->rule( 'Cart', 'fr', 'Panier' ),
		);
		$after  = array(
			$this->rule( 'Cart', 'fr', 'Panier' ),      // Reordered, same effect.
			$this->rule( 'Cloud', 'fr', 'Nuage' ),      // Narrowed: now only French, and different.
			$this->rule( 'Dashboard', 'de', 'Armaturenbrett' ), // Retranslated.
			$this->rule( 'Checkout', '', 'Checkout' ),  // New.
		);

		$changed = Glossary::changed( $before, $after, array( 'de', 'fr' ) );
		ksort( $changed );

		$this->assertSame(
			array(
				'Checkout'  => array( 'de', 'fr' ),
				'Cloud'     => array( 'de', 'fr' ),
				'Dashboard' => array( 'de' ),
			),
			$changed
		);
	}
}
