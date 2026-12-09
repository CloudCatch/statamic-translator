<?php
declare( strict_types=1 );

namespace Localepro\Statamic\HTML;

use WP_HTML_Tag_Processor;

/**
 * The marker vocabulary for sentences that contain inline markup.
 *
 * A sentence broken across text nodes cannot be translated well:
 *
 *     <p>Read our <a href="/pricing">pricing guide</a> today.</p>
 *
 * sent as "Read our", "pricing guide", "today." gives the translator no way to
 * fix word order or agreement. Instead the sentence travels as one string with
 * each inline element reduced to a numbered marker:
 *
 *     Read our <a Data-lt="1">pricing guide</a> today.
 *
 * The real attributes stay behind in the document, so an href, a class, or a
 * tracking parameter is never sent to a provider and can never come back altered.
 *
 * The markers keep their original tag names because translation engines handle
 * known HTML elements far better than invented ones.
 */
final class InlineMarkup {

	/**
	 * Attribute carrying a marker's number.
	 */
	public const ATTRIBUTE = 'Data-lt';

	/**
	 * Sanitize a hand-written override while preserving its inline markers.
	 *
	 * A manual translation of a marked-up sentence is edited in marker form --
	 * `Read our <a Data-lt="0">pricing guide</a> today.` -- so the usual
	 * `sanitize_textarea_field()` cannot be used: it strips every tag, which
	 * deletes the very markers the renderer aligns against. Instead only the
	 * inline marker elements survive, and only carrying `Data-lt`: a pasted
	 * `href`, `onclick`, `<script>` or block-level tag is dropped, the same as
	 * any other untrusted admin input.
	 *
	 * @param string $manual Proposed manual override.
	 */
	public static function sanitizeManual( string $manual ): string {
		$allowed = array();
		foreach ( ElementRules::inlineTags() as $tag ) {
			$allowed[ strtolower( $tag ) ] = array( self::ATTRIBUTE => true );
		}

		return trim( wp_kses( $manual, $allowed ) );
	}

	/**
	 * Opening marker for an inline element.
	 *
	 * @param string $tag   Upper-case tag name.
	 * @param int    $index Marker number.
	 */
	public static function open( string $tag, int $index ): string {
		return sprintf( '<%s %s="%d">', strtolower( $tag ), self::ATTRIBUTE, $index );
	}

	/**
	 * Closing marker for an inline element.
	 *
	 * @param string $tag Upper-case tag name.
	 */
	public static function close( string $tag ): string {
		return sprintf( '</%s>', strtolower( $tag ) );
	}

	/**
	 * Marker for a void inline element such as a line break.
	 *
	 * @param string $tag   Upper-case tag name.
	 * @param int    $index Marker number.
	 */
	public static function void( string $tag, int $index ): string {
		return sprintf( '<%s %s="%d">', strtolower( $tag ), self::ATTRIBUTE, $index );
	}

	/**
	 * Character-encode text so it can sit beside markers as valid HTML.
	 *
	 * The document's own text arrives decoded, so "Fish & chips" has to become
	 * "Fish &amp; chips" before a provider is told it is reading HTML. {@see parse()}
	 * decodes it again on the way back.
	 *
	 * @param string $text Decoded text.
	 */
	public static function encode( string $text ): string {
		return htmlspecialchars( $text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Undo {@see encode()}.
	 *
	 * @param string $html Character-encoded text.
	 */
	public static function decode( string $html ): string {
		return html_entity_decode( $html, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
	}

	/**
	 * Split a marked-up sentence into its markers and the text between them.
	 *
	 * The result always holds one more region than it holds markers, so an empty
	 * region stands for "nothing between these two markers". Reading the markers
	 * as a signature is what proves a translation came back with its structure
	 * intact; comparing the regions is what puts the words back in the document.
	 *
	 * @param string $markup Sentence with markers.
	 * @return array{signature: string[], regions: string[]}
	 */
	public static function parse( string $markup ): array {
		if ( ! class_exists( WP_HTML_Tag_Processor::class ) ) {
			return array(
				'signature' => array(),
				'regions'   => array( $markup ),
			);
		}

		$processor = new WP_HTML_Tag_Processor( $markup );
		$signature = array();
		$regions   = array( '' );
		$current   = 0;

		while ( $processor->next_token() ) {
			$type = (string) $processor->get_token_type();

			if ( '#tag' !== $type ) {
				$regions[ $current ] .= $processor->get_modifiable_text();
				continue;
			}

			$tag = strtolower( (string) $processor->get_tag() );

			if ( $processor->is_tag_closer() ) {
				$signature[] = '/' . $tag;
			} else {
				$index = $processor->get_attribute( self::ATTRIBUTE );

				// A tag the provider invented has no number and cannot be placed.
				$signature[] = $tag . '#' . ( is_string( $index ) ? trim( $index ) : '?' );
			}

			++$current;
			$regions[ $current ] = '';
		}

		return array(
			'signature' => $signature,
			'regions'   => $regions,
		);
	}

	/**
	 * Line up a translated sentence with the regions of the source sentence.
	 *
	 * Returns null when the translation came back with a different marker
	 * structure — a dropped link, an invented tag, a renumbered marker. In that
	 * case the caller keeps the source text rather than writing words into the
	 * wrong elements.
	 *
	 * @param string $source      Source sentence with markers.
	 * @param string $translation Translated sentence with markers.
	 * @return string[]|null Translated regions in source order, or null on a mismatch.
	 */
	public static function align( string $source, string $translation ): ?array {
		$from = self::parse( $source );
		$to   = self::parse( $translation );

		if ( $from['signature'] === $to['signature'] ) {
			return $to['regions'];
		}

		$to = self::rejoinSplitMarkers( $to );

		return $from['signature'] === $to['signature'] ? $to['regions'] : null;
	}

	/**
	 * Put an element back together that the provider translated as two.
	 *
	 * Engines sometimes close a marker and immediately reopen it with the same
	 * number, turning one link into two halves of itself. The number says the two
	 * halves are the same element, so they are joined and whatever sat between
	 * them moves inside — which is where it was in the source.
	 *
	 * @param array{signature: string[], regions: string[]} $parsed Parsed translation.
	 * @return array{signature: string[], regions: string[]} Parsed translation with repeats joined.
	 */
	private static function rejoinSplitMarkers( array $parsed ): array {
		$signature = $parsed['signature'];
		$regions   = $parsed['regions'];
		$index     = 0;
		$markers   = count( $signature );

		while ( $index < $markers - 1 ) {
			$closer = $signature[ $index ];
			$opener = $signature[ $index + 1 ];

			if ( ! str_starts_with( $closer, '/' ) || str_starts_with( $opener, '/' ) ) {
				++$index;
				continue;
			}

			$tag  = substr( $closer, 1 );
			$open = explode( '#', $opener );

			if ( $open[0] !== $tag || ! self::openedBy( $signature, $index, $opener ) ) {
				++$index;
				continue;
			}

			array_splice( $signature, $index, 2 );
			$joined = $regions[ $index ] . $regions[ $index + 1 ] . $regions[ $index + 2 ];
			array_splice( $regions, $index, 3, array( $joined ) );
			$markers -= 2;
		}

		return array(
			'signature' => $signature,
			'regions'   => $regions,
		);
	}

	/**
	 * Whether the marker closed at this position was opened by the same marker.
	 *
	 * @param string[] $signature Markers in order.
	 * @param int      $closed_at Position of the closing marker.
	 * @param string   $opener    Opening marker to match, such as "a#0".
	 */
	private static function openedBy( array $signature, int $closed_at, string $opener ): bool {
		for ( $index = $closed_at - 1; $index >= 0; $index-- ) {
			if ( ! str_starts_with( $signature[ $index ], '/' ) ) {
				return $signature[ $index ] === $opener;
			}
		}

		return false;
	}
}
