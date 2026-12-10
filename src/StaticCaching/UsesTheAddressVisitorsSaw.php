<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\StaticCaching;

use Illuminate\Http\Request;

/**
 * Keys a cached page by the address the visitor asked for.
 *
 * The locale middleware rewrites `/es/about` to `/about` so Statamic can route it. Left alone,
 * the static cache would then store the Spanish page under the English address, and serve it
 * to everyone who asked for the English one.
 */
trait UsesTheAddressVisitorsSaw
{
    public const ORIGINAL_URI = 'translator.original_uri';

    public function getUrl(Request $request)
    {
        $original = $request->attributes->get(self::ORIGINAL_URI);

        if (! is_string($original) || $original === '') {
            return parent::getUrl($request);
        }

        $server                = $request->server->all();
        $server['REQUEST_URI'] = $original;

        $query = (string) parse_url($original, PHP_URL_QUERY);

        if ($query !== '') {
            $server['QUERY_STRING'] = $query;
        } else {
            unset($server['QUERY_STRING']);
        }

        return parent::getUrl($request->duplicate(null, null, null, null, null, $server));
    }
}
