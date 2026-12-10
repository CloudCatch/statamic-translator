<?php
declare( strict_types=1 );

namespace CloudCatch\StatamicTranslator\Providers;

/**
 * What a provider error means for the next request, not just this one.
 *
 * A 429 is seconds. DeepL's 456 and Google's daily cap are hours or the rest
 * of the month. Treating those as the same thing -- fail this page, try again
 * on the next visitor -- is how a spent quota becomes a failed HTTP call on
 * every uncached view, and how the fallback provider starts burning its
 * budget too.
 */
final class ProviderError {

	public const QUOTA       = 'quota';
	public const THROTTLED   = 'throttled';
	public const UNAVAILABLE = 'unavailable';

	/**
	 * DeepL's dedicated "this billing period is spent" status.
	 */
	private const STATUS_QUOTA = 456;

	/**
	 * Status meaning "you are going too fast", unless the body says otherwise.
	 */
	private const STATUS_THROTTLED = 429;

	/**
	 * Body markers that turn a 403 or 429 into a quota refusal.
	 *
	 * Not the word "limit" on its own: "rate limit" is a 429 we should retry.
	 *
	 * @var string[]
	 */
	private const QUOTA_MARKERS = array(
		'dailyLimitExceeded',
		'userRateLimitExceeded',
		'RESOURCE_EXHAUSTED',
		'quota exceeded',
		'Quota exceeded',
		'Quota Exceeded',
		'exceeded its free quota', // Microsoft 403001: the free tier's month is spent.
	);

	/**
	 * Classify a transport or HTTP outcome.
	 *
	 * @param int    $code         HTTP status, or 0 when nothing arrived.
	 * @param string $detail       Safe error text or response body.
	 * @param bool   $is_transport Whether the failure was reaching the provider at all.
	 * @return string One of the constants, or an empty string for an ordinary error.
	 */
	public static function classify( int $code, string $detail = '', bool $is_transport = false ): string {
		if ( $is_transport || 0 === $code ) {
			return self::UNAVAILABLE;
		}

		if ( self::STATUS_QUOTA === $code ) {
			return self::QUOTA;
		}

		if ( $code >= 500 ) {
			return self::UNAVAILABLE;
		}

		if ( ( 403 === $code || self::STATUS_THROTTLED === $code ) && self::looksLikeQuota( $detail ) ) {
			return self::QUOTA;
		}

		if ( self::STATUS_THROTTLED === $code ) {
			return self::THROTTLED;
		}

		return '';
	}

	/**
	 * Whether the body is a spent budget rather than a momentary throttle.
	 *
	 * @param string $detail Error text or response body.
	 */
	private static function looksLikeQuota( string $detail ): bool {
		foreach ( self::QUOTA_MARKERS as $marker ) {
			if ( str_contains( $detail, $marker ) ) {
				return true;
			}
		}

		return false;
	}
}
