<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use CloudCatch\StatamicTranslator\Routing\LanguageRedirector;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends a first-time visitor to the language their browser asks for.
 *
 * Runs inside the web group, after the session has started, because "is this person signed
 * in?" cannot be answered any earlier.
 */
final class RedirectToPreferredLanguage
{
    public function __construct(private readonly LanguageRedirector $redirector)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $destination = $this->redirector->destination($request);

        if ($destination !== null) {
            return redirect()->to($destination, 302);
        }

        return $next($request);
    }
}
