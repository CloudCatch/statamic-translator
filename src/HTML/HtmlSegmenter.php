<?php
declare( strict_types=1 );

namespace CloudCatch\StatamicTranslator\HTML;

use CloudCatch\StatamicTranslator\Contracts\Segmenter;
use CloudCatch\StatamicTranslator\Dto\Segment;
use CloudCatch\StatamicTranslator\Support\MetricsCollector;
use CloudCatch\StatamicTranslator\Support\TextNormalizer;


/**
 * Segmenter built on the WordPress HTML API ({@see HtmlProcessor}).
 *
 * The MVP works at text-node and attribute granularity. It deliberately does not
 * use regular expressions to rewrite HTML. Inline-markup-aware placeholder
 * segmentation can be added later behind the {@see Segmenter} contract without
 * changing persistence or translation APIs.
 */
final class HtmlSegmenter implements Segmenter {

	/**
	 * Elements whose entire subtree must not be translated.
	 */
	private const SKIP = array(
		'CODE',
		'PRE',
		'SVG',
		'NOSCRIPT',
	);

	/**
	 * Translatable attributes, on any element.
	 */
	private const ATTRIBUTES = array( 'alt', 'title', 'placeholder', 'aria-label' );

	/**
	 * Translatable attributes that only carry a label on specific elements.
	 *
	 * Data attributes are labels by convention rather than by spec, so they are
	 * read only where a theme or plugin is likely to be storing display text.
	 */
	private const TAG_ATTRIBUTES = array(
		'A'      => array( 'data-title', 'data-tooltip' ),
		'TD'     => array( 'data-title' ),
		'BUTTON' => array( 'value' ),
	);

	/**
	 * Input types whose value attribute is a visible button label.
	 */
	private const VALUE_INPUTS = array( 'submit', 'button', 'reset' );

	/**
	 * Meta tags whose content is prose shown in search results or social cards.
	 */
	private const META_CONTENT = array(
		'description',
		'og:title',
		'og:description',
		'og:site_name',
		'og:image:alt',
		'twitter:title',
		'twitter:description',
		'twitter:image:alt',
	);

	/**
	 * Groups planned by the last extraction, and the document they came from.
	 *
	 * Extraction and replacement always run over the same HTML in one request, so
	 * keeping the plan means the document is parsed twice, as before, rather than
	 * three times.
	 *
	 * @var array<int, array{source:string, lead:string, trail:string, html:bool, slots:array<int, array{ordinal:int, region:int}>}>|null
	 */
	private ?array $plan = null;

	/**
	 * The document {@see $plan} was built from.
	 *
	 * @var string
	 */
	private string $planned_html = '';

	/**
	 * Segment documents using the WordPress HTML API.
	 *
	 * @param TextNormalizer   $normalizer Normalizer applied to every discovered string.
	 * @param MetricsCollector $metrics    Request metrics store.
	 */
	public function __construct(
		private readonly TextNormalizer $normalizer,
		private readonly MetricsCollector $metrics
	) {}

	/**
	 * Collect every translatable string in a document.
	 *
	 * @param string $html Rendered HTML.
	 * @return Segment[] Segments in document order.
	 */
	public function extract( string $html ): array {
		if ( ! class_exists( HtmlProcessor::class ) ) {
			return array();
		}

		/**
		 * Segments discovered so far.
		 *
		 * @var Segment[] $segments
		 */
		$segments = array();

		$this->plan         = $this->walk(
			$html,
			true,
			function ( string $core ) use ( &$segments ): ?string {
				$this->collect( $segments, $core, Segment::TYPE_ATTRIBUTE );

				return null; // No mutation during extraction.
			},
			null
		);
		$this->planned_html = $html;

		foreach ( $this->plan as $group ) {
			$this->collect( $segments, $group['source'], Segment::TYPE_TEXT, $group['html'] );
		}

		return $segments;
	}

	/**
	 * Add a discovered string to the segment list unless a filter rejects it.
	 *
	 * @param Segment[] $segments Segments collected so far, by reference.
	 * @param string    $core     Discovered string.
	 * @param string    $type     Segment type.
	 * @param bool      $is_html  Whether the string carries inline markup.
	 */
	private function collect( array &$segments, string $core, string $type, bool $is_html = false ): void {
		$segment = new Segment( $core, '', $type, $is_html );

		/**
		 * Filter whether a specific segment should be translated.
		 *
		 * @param bool    $should  Whether to translate.
		 * @param Segment $segment The segment.
		 */
		if ( ! \CloudCatch\StatamicTranslator\Support\Hooks::filter( 'translator_should_translate_segment', true, $segment ) ) {
			return;
		}

		$segments[] = $segment;
	}

	/**
	 * Swap translated strings back into the document.
	 *
	 * @param string                $html         Rendered HTML.
	 * @param array<string, string> $translations Translation keyed by the original core string.
	 * @return string Translated HTML.
	 */
	public function replace( string $html, array $translations ): string {
		if ( array() === $translations || ! class_exists( HtmlProcessor::class ) ) {
			return $html;
		}

		$plan = $this->planned_html === $html && null !== $this->plan
			? $this->plan
			: $this->walk( $html, false, static fn(): ?string => null, null );

		$replacements = $this->replacementsFor( $plan, $translations );

		$html = $this->walk(
			$html,
			false,
			static fn( string $core ): ?string => $translations[ $core ] ?? null,
			$replacements
		);

		// The document has been rewritten; the plan describes the old one.
		$this->plan         = null;
		$this->planned_html = '';

		return $html;
	}

	/**
	 * Work out the new text for every text node, sentence by sentence.
	 *
	 * A translation that came back with its markers rearranged is dropped rather
	 * than guessed at: the visitor sees the source sentence instead of words
	 * landing outside the link they belong in.
	 *
	 * @param array<int, array{source:string, lead:string, trail:string, html:bool, slots:array<int, array{ordinal:int, region:int}>}> $plan         Planned sentences.
	 * @param array<string, string>                                                                                                    $translations Translation keyed by source string.
	 * @return array<int, string> Replacement text keyed by text-node ordinal.
	 */
	private function replacementsFor( array $plan, array $translations ): array {
		$replacements = array();

		foreach ( $plan as $group ) {
			$translation = $translations[ $group['source'] ] ?? null;

			if ( null === $translation ) {
				continue;
			}

			// A sentence with no markers is plain text on both sides: reading it as
			// HTML would only give a stray "<" the chance to look like a tag.
			if ( ! $group['html'] ) {
				$this->assignRegions( $replacements, $group, array( $translation ) );
				continue;
			}

			$regions = InlineMarkup::align( $group['source'], $translation );

			if ( null === $regions ) {
				$this->metrics->increment( 'html.structure_mismatch' );
				continue;
			}

			$this->assignRegions( $replacements, $group, $regions );
		}

		return $replacements;
	}

	/**
	 * Hand each translated region to the text node it belongs in.
	 *
	 * Two text nodes can share a region when something untranslatable sits between
	 * them, so the first one takes the words and the rest are emptied. Text in a
	 * region with no text node of its own joins the nearest one before it, which
	 * keeps a translation that grew a new fragment from losing it.
	 *
	 * @param array<int, string>                                                                                           $replacements Replacements so far, by reference.
	 * @param array{source:string, lead:string, trail:string, html:bool, slots:array<int, array{ordinal:int, region:int}>} $group        Planned sentence.
	 * @param string[]                                                                                                     $regions      Translated regions.
	 */
	private function assignRegions( array &$replacements, array $group, array $regions ): void {
		$by_region = array();

		foreach ( $group['slots'] as $slot ) {
			$by_region[ $slot['region'] ][] = $slot['ordinal'];
		}

		$pending  = '';
		$assigned = array();

		foreach ( $regions as $index => $text ) {
			$ordinals = $by_region[ $index ] ?? array();

			if ( array() === $ordinals ) {
				$pending .= $text;
				continue;
			}

			$first                  = array_shift( $ordinals );
			$replacements[ $first ] = $pending . $text;
			$assigned[]             = $first;
			$pending                = '';

			foreach ( $ordinals as $ordinal ) {
				$replacements[ $ordinal ] = '';
			}
		}

		if ( '' !== $pending && array() !== $assigned ) {
			$last                   = (int) end( $assigned );
			$replacements[ $last ] .= $pending;
		}

		// The whitespace that framed the sentence in the document is not the
		// translator's to change.
		$first_ordinal = (int) ( $group['slots'][0]['ordinal'] ?? 0 );
		$last_ordinal  = (int) ( end( $group['slots'] )['ordinal'] ?? 0 );

		if ( isset( $replacements[ $first_ordinal ] ) ) {
			$replacements[ $first_ordinal ] = $group['lead'] . $replacements[ $first_ordinal ];
		}

		if ( isset( $replacements[ $last_ordinal ] ) ) {
			$replacements[ $last_ordinal ] .= $group['trail'];
		}
	}

	/**
	 * Traverse HTML once, either planning sentences or writing translations back.
	 *
	 * Both passes run this same code so that text nodes are numbered identically:
	 * the plan refers to text nodes by their position in this traversal, and the
	 * writing pass hands each one the text the plan assigned to it.
	 *
	 * @param string             $html       HTML to traverse.
	 * @param bool               $measure    Whether to record metrics for this pass (extraction
	 *                                       only, so a document is never counted twice).
	 * @param callable           $attributes fn(string $core): ?string for translatable attributes.
	 * @param array<int, string> $written    Replacement text keyed by text-node ordinal, or null
	 *                                       to plan instead of write.
	 * @return ($written is null ? array<int, array{source:string, lead:string, trail:string, html:bool, slots:array<int, array{ordinal:int, region:int}>}> : string)
	 */
	private function walk( string $html, bool $measure, callable $attributes, ?array $written ) {
		$processor = new HtmlProcessor( $html );
		$group     = new GroupBuilder( $this->normalizer );
		$grouping  = $this->groupsInlineMarkup();
		$rules     = ElementRules::snapshot();

		// Element whose subtree is currently being skipped, and how many same-named
		// elements are nested inside it. Matching on the tag name rather than tracking
		// every open element keeps the skip region intact through implied end tags,
		// which real pages are full of.
		$skip_tag     = null;
		$skip_nesting = 0;
		$mutated      = false;
		$ordinal      = 0;
		$plan         = array();

		while ( $processor->nextToken() ) {
			$type = $processor->tokenType();

			if ( '#tag' === $type ) {
				$tag = (string) $processor->tag();

				if ( null !== $skip_tag ) {
					if ( $tag === $skip_tag ) {
						if ( $processor->isTagCloser() ) {
							--$skip_nesting;
							if ( 0 === $skip_nesting ) {
								$skip_tag = null;
							}
						} elseif ( ! $processor->hasSelfClosingFlag() ) {
							++$skip_nesting;
						}
					}

					continue;
				}

				$excluded = ElementRules::isExcluded( $processor, $tag, $rules );
				$inline   = $grouping && ! $excluded && ElementRules::isInline( $tag, $rules );

				if ( ! $inline ) {
					$this->closeGroup( $group, $plan );
				}

				if ( $processor->isTagCloser() ) {
					if ( $inline ) {
						$group->close( $tag );
					}

					continue;
				}

				if ( $excluded ) {
					if ( $measure ) {
						// Author-declared exclusions only; skipping <script> and friends is not news.
						$this->metrics->increment( 'segments.excluded' );
					}

					if ( ElementRules::hasSubtree( $processor, $tag ) ) {
						$skip_tag     = $tag;
						$skip_nesting = 1;
					}

					continue;
				}

				$mutated = $this->handleAttributes( $processor, $tag, $attributes ) || $mutated;

				// <title> is rawtext, so its content belongs to this token, and it is
				// worth translating for SEO.
				if ( 'TITLE' === $tag ) {
					$mutated = $this->handleText( $processor, $group, $plan, $ordinal, $written ) || $mutated;
					$this->closeGroup( $group, $plan );
					continue;
				}

				if ( $inline ) {
					if ( ElementRules::isVoid( $tag ) || $processor->hasSelfClosingFlag() ) {
						$group->void( $tag );
					} else {
						$group->open( $tag );
					}

					continue;
				}

				if ( in_array( $tag, self::SKIP, true ) && ElementRules::hasSubtree( $processor, $tag ) ) {
					$skip_tag     = $tag;
					$skip_nesting = 1;
				}

				continue;
			}

			if ( '#text' === $type && null === $skip_tag ) {
				$mutated = $this->handleText( $processor, $group, $plan, $ordinal, $written ) || $mutated;

				if ( ! $grouping ) {
					$this->closeGroup( $group, $plan );
				}
			}
		}

		$this->closeGroup( $group, $plan );

		if ( null === $written ) {
			return $plan;
		}

		return $mutated ? $processor->updatedHtml() : $html;
	}

	/**
	 * End the current sentence and keep it if it holds anything translatable.
	 *
	 * @param GroupBuilder                                                                                                            $group Sentence being built.
	 * @param array<int, array{source:string, lead:string, trail:string, html:bool, slots:array<int, array{ordinal:int, region:int}>}> $plan  Sentences so far, by reference.
	 */
	private function closeGroup( GroupBuilder $group, array &$plan ): void {
		if ( $group->isEmpty() ) {
			return;
		}

		$flushed = $group->flush();

		if ( null !== $flushed ) {
			$plan[] = $flushed;
		}
	}

	/**
	 * Handle the modifiable text of the current token.
	 *
	 * Planning records the text as part of the current sentence; writing puts the
	 * translation assigned to this text node into the document.
	 *
	 * @param HtmlProcessor    $processor Processor positioned on a text/rawtext token.
	 * @param GroupBuilder            $group     Sentence being built.
	 * @param array<int, array<mixed>> $plan     Sentences so far, by reference.
	 * @param int                      $ordinal   Text-node counter, by reference.
	 * @param array<int, string>|null  $written   Replacements by ordinal, or null when planning.
	 * @return bool Whether the text was mutated.
	 */
	private function handleText( HtmlProcessor $processor, GroupBuilder $group, array &$plan, int &$ordinal, ?array $written ): bool {
		unset( $plan );

		$raw = $processor->modifiableText();

		if ( '' === $raw ) {
			return false;
		}

		$position = $ordinal;
		++$ordinal;

		if ( null === $written ) {
			$group->text( $raw, $position );

			return false;
		}

		if ( ! isset( $written[ $position ] ) ) {
			return false;
		}

		$processor->setModifiableText( $written[ $position ] );

		return true;
	}

	/**
	 * Whether sentences are collected across inline markup.
	 */
	private function groupsInlineMarkup(): bool {
		/**
		 * Filter whether a sentence containing inline markup travels as one string.
		 *
		 * @param bool $group Whether to group across inline elements.
		 */
		return (bool) \CloudCatch\StatamicTranslator\Support\Hooks::filter( 'translator_group_inline_markup', true );
	}

	/**
	 * Handle translatable attributes of the current opening tag.
	 *
	 * @param HtmlProcessor $processor Processor positioned on an opening tag.
	 * @param string                $tag       Upper-case tag name.
	 * @param callable              $callback  Segment callback.
	 * @return bool Whether any attribute was mutated.
	 */
	private function handleAttributes( HtmlProcessor $processor, string $tag, callable $callback ): bool {
		$mutated = false;

		foreach ( $this->attributesFor( $processor, $tag ) as $attr ) {
			$value = $processor->attribute( $attr );
			if ( ! is_string( $value ) || ! $this->normalizer->isTranslatable( $value ) ) {
				continue;
			}

			$core = trim( $value );
			if ( '' === $core ) {
				continue;
			}

			$replacement = $callback( $core, Segment::TYPE_ATTRIBUTE );
			if ( null === $replacement ) {
				continue;
			}

			$processor->setAttribute( $attr, $replacement );
			$mutated = true;
		}

		return $mutated;
	}

	/**
	 * Which attributes of the current element hold translatable text.
	 *
	 * @param HtmlProcessor $processor Processor positioned on an opening tag.
	 * @param string                $tag       Upper-case tag name.
	 * @return string[]
	 */
	private function attributesFor( HtmlProcessor $processor, string $tag ): array {
		// A <link> title names a feed or an alternate stylesheet for the browser, not
		// for the reader, so translating it costs a segment nobody will ever see.
		$attributes = 'LINK' === $tag ? array() : self::ATTRIBUTES;

		if ( isset( self::TAG_ATTRIBUTES[ $tag ] ) ) {
			$attributes = array_merge( $attributes, self::TAG_ATTRIBUTES[ $tag ] );
		}

		if ( 'INPUT' === $tag ) {
			$type = $processor->attribute( 'type' );

			if ( is_string( $type ) && in_array( strtolower( trim( $type ) ), self::VALUE_INPUTS, true ) ) {
				$attributes[] = 'value';
			}
		}

		if ( 'META' === $tag && $this->isTranslatableMeta( $processor ) ) {
			$attributes[] = 'content';
		}

		/**
		 * Filter the attributes read for translatable text on an element.
		 *
		 * @param string[] $attributes Attribute names.
		 * @param string   $tag        Upper-case tag name.
		 */
		return (array) \CloudCatch\StatamicTranslator\Support\Hooks::filter( 'translator_translatable_attributes', $attributes, $tag );
	}

	/**
	 * Whether a meta element carries prose rather than machine metadata.
	 *
	 * @param HtmlProcessor $processor Processor positioned on a meta tag.
	 */
	private function isTranslatableMeta( HtmlProcessor $processor ): bool {
		foreach ( array( 'name', 'property' ) as $attribute ) {
			$value = $processor->attribute( $attribute );

			if ( is_string( $value ) && in_array( strtolower( trim( $value ) ), self::META_CONTENT, true ) ) {
				return true;
			}
		}

		return false;
	}
}
