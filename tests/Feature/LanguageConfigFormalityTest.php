<?php
declare( strict_types=1 );

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Tests\TestCase;

/**
 * The register map only ever names languages the site serves and choices
 * the provider has a word for.
 *
 * @covers \CloudCatch\StatamicTranslator\Language\LanguageConfigRepository
 */
final class LanguageConfigFormalityTest extends TestCase {

	public function test_registers_are_kept_for_enabled_languages_only(): void {
		\CloudCatch\StatamicTranslator\Tests\Support\Options::set(
			array(
				'source'    => 'en',
				'enabled'   => array( 'de', 'fr' ),
				'formality' => array(
					'de' => 'more',
					'fr' => 'less',
					'es' => 'more',
				),
			)
		);

		$config = new LanguageConfigRepository();

		$this->assertSame(
			array(
				'de' => 'more',
				'fr' => 'less',
			),
			$config->all()['formality']
		);
		$this->assertSame( 'more', $config->formality( 'de' ) );
		$this->assertSame( '', $config->formality( 'es' ) );
	}

	public function test_default_and_unknown_values_are_not_stored(): void {
		\CloudCatch\StatamicTranslator\Tests\Support\Options::set(
			array(
				'source'    => 'en',
				'enabled'   => array( 'de', 'fr', 'it' ),
				'formality' => array(
					'de' => 'default',
					'fr' => '',
					'it' => 'shouty',
				),
			)
		);

		$this->assertSame( array(), ( new LanguageConfigRepository() )->all()['formality'] );
	}

	public function test_locale_keys_are_normalized_and_values_case_insensitive(): void {
		\CloudCatch\StatamicTranslator\Tests\Support\Options::set(
			array(
				'source'    => 'en',
				'enabled'   => array( 'pt-br' ),
				'formality' => array( 'pt_BR' => ' MORE ' ),
			)
		);

		$config = new LanguageConfigRepository();

		$this->assertSame( array( 'pt-br' => 'more' ), $config->all()['formality'] );
		$this->assertSame( 'more', $config->formality( 'pt_BR' ) );
	}

	public function test_saving_drops_the_register_of_a_language_being_removed(): void {
		\CloudCatch\StatamicTranslator\Tests\Support\Options::set(
			array(
				'source'    => 'en',
				'enabled'   => array( 'de', 'fr' ),
				'formality' => array(
					'de' => 'more',
					'fr' => 'less',
				),
			)
		);

		$config = new LanguageConfigRepository();
		$config->save( array( 'enabled' => array( 'fr' ) ) );

		$this->assertSame( array( 'fr' => 'less' ), $config->all()['formality'] );
	}

	public function test_quality_on_first_view_is_off_unless_asked_for(): void {
		\CloudCatch\StatamicTranslator\Tests\Support\Options::set(
			array(
				'source'  => 'en',
				'enabled' => array( 'de' ),
			)
		);

		$this->assertFalse( ( new LanguageConfigRepository() )->all()['mt_quality_first_view'] );

		\CloudCatch\StatamicTranslator\Tests\Support\Options::set(
			array(
				'source'                => 'en',
				'enabled'               => array( 'de' ),
				'mt_quality_first_view' => '1',
			)
		);

		$this->assertTrue( ( new LanguageConfigRepository() )->all()['mt_quality_first_view'] );
	}
}
