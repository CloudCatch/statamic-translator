<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Http;

/**
 * A request that could not be made (DNS failure, timeout, TLS error).
 *
 * Transports return one of these in the slot of a failed request instead of
 * throwing, so one bad request never discards its siblings.
 */
final class TransportError
{
    public function __construct(public readonly string $message, public readonly string $code = 'transport_error')
    {
    }
}
