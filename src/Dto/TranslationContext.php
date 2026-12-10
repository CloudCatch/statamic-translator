<?php
declare( strict_types=1 );

namespace CloudCatch\StatamicTranslator\Dto;

/**
 * Extra information supplied to an AI refinement pass.
 *
 * Machine translation deliberately ignores this: it optimizes for speed and
 * determinism. Refinement uses it to improve phrasing, tone, and terminology.
 */
final class TranslationContext {

	/**
	 * The site and page information an AI refinement pass can draw on.
	 *
	 * @param string                $source_locale Source locale.
	 * @param string                $target_locale Target locale.
	 * @param array<string, string> $glossary      Source term => required translation.
	 * @param string                $brand_voice   Free-form tone/voice guidance.
	 * @param int                   $object_id     Related post id, when known.
	 * @param array<string, string> $examples      Source => translation pairs a person on this
	 *                                             site has already approved, for the model to
	 *                                             match in register and terminology.
	 * @param string                $page_title    Title of the page the strings sit on, when known.
	 * @param string                $instructions  Plain-language rules for this target language
	 *                                             ("keep calls to action short", "use the
	 *                                             Swiss spelling").
	 * @param string                $formality     Register the first pass was asked for: one of
	 *                                             LanguageConfigRepository::REGISTERS, or ''.
	 */
	public function __construct(
		public readonly string $source_locale,
		public readonly string $target_locale,
		public readonly array $glossary = array(),
		public readonly string $brand_voice = '',
		public readonly int $object_id = 0,
		public readonly array $examples = array(),
		public readonly string $page_title = '',
		public readonly string $instructions = '',
		public readonly string $formality = ''
	) {}
}
