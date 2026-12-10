<?php
declare( strict_types=1 );

namespace CloudCatch\StatamicTranslator\Contracts;

use CloudCatch\StatamicTranslator\Inventory\Surface;

/**
 * Notes which stored strings a render resolved.
 *
 * {@see \CloudCatch\StatamicTranslator\Translation\TranslationService} reports every identity it
 * looks up, whichever entry point asked, so a page's inventory is what the
 * pipeline actually used rather than a second guess at it.
 */
interface SegmentRecorder {

	/**
	 * Whether anything is being recorded on this request.
	 *
	 * Asked before building the arguments to {@see record()}, so an ordinary
	 * visitor request pays for one method call and nothing else.
	 */
	public function isRecording(): bool;

	/**
	 * Note one identity the pipeline resolved.
	 *
	 * @param array{hash:string, source:string, normalized:string, context:string, is_html:bool} $identity Identity as the deduplicator produced it.
	 * @param Surface                                                                            $surface  Where on the page it was found.
	 */
	public function record( array $identity, Surface $surface ): void;
}
