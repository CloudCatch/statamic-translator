<?php
declare( strict_types=1 );

namespace CloudCatch\StatamicTranslator\Dto;

/**
 * A stored translation record joined with its segment identity.
 *
 * The "effective" value follows the rule: manual overrides win over automatic.
 */
final class Translation {

	/**
	 * A translation of one segment into one locale, as stored in the database.
	 *
	 * @param int                $id                       Translation row id (0 for transient/unsaved).
	 * @param int                $segment_id               Owning segment id.
	 * @param string             $source_hash              Segment source hash.
	 * @param string             $locale                   Target locale.
	 * @param string|null        $automatic_translation    Machine translation, if any.
	 * @param string|null        $manual_translation       Manual override, if any.
	 * @param TranslationStatus $status            Lifecycle status.
	 * @param bool               $is_locked                Whether the record is protected from automatic overwrite.
	 * @param string             $provider                 Provider name that produced the automatic translation.
	 * @param string             $model                    Model identifier, if reported.
	 * @param string             $source_hash_at_translation Source hash captured when created (for stale detection).
	 */
	public function __construct(
		public readonly int $id,
		public readonly int $segment_id,
		public readonly string $source_hash,
		public readonly string $locale,
		public readonly ?string $automatic_translation,
		public readonly ?string $manual_translation,
		public readonly TranslationStatus $status,
		public readonly bool $is_locked,
		public readonly string $provider = '',
		public readonly string $model = '',
		public readonly string $source_hash_at_translation = ''
	) {}

	/**
	 * The value that should be rendered: manual override wins, else automatic.
	 *
	 * An empty manual cell is not an override. It is the same as no manual
	 * value, which is how a spreadsheet says it has nothing to say about
	 * that column.
	 */
	public function effective(): ?string {
		return $this->isManual() ? $this->manual_translation : $this->automatic_translation;
	}

	/**
	 * Whether a manual override is present.
	 */
	public function isManual(): bool {
		return null !== $this->manual_translation && '' !== $this->manual_translation;
	}
}
