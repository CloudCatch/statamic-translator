<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Contracts;

use CloudCatch\StatamicTranslator\Http\Response;
use CloudCatch\StatamicTranslator\Http\TransportError;

/**
 * Dispatches a set of POST requests as one operation.
 *
 * Translation providers cap how many strings fit in a request, so a large page
 * unavoidably becomes several requests. Handing them over together lets an
 * implementation run them concurrently, which turns page size into bytes on the
 * wire rather than round trips end to end.
 */
interface HttpTransport
{
    /**
     * Send every request and return the outcomes in the same order.
     *
     * Implementations must not throw: a request that could not be made is
     * reported as a TransportError in its slot.
     *
     * @param  array<int, array{url:string, args:array<string, mixed>}>  $requests  Requests to send.
     * @return array<int, Response|TransportError> Responses keyed like $requests.
     */
    public function postMany(array $requests): array;
}
