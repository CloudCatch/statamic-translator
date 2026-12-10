<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Mail;

use Illuminate\Http\Request;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Routing\Router;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Support\Locales;
use CloudCatch\StatamicTranslator\Support\RequestContext;
use Statamic\Facades\User;
use Symfony\Component\Mime\Email;

/**
 * Which language one email is sent in. An empty string means the language the site is written in.
 *
 * Order of authority: a message that names its own language, then each recipient's profile, then
 * the language the visitor was reading when they triggered the mail. Only a visitor inherits that
 * last one. Two recipients who read different languages get the source, because neither of them
 * getting the wrong one matters more than one of them getting the right one.
 */
final class RecipientLocale
{
    /** A mailable may name the language of one message with this header. It is removed before sending. */
    public const HEADER = 'X-Translator-Locale';

    public function __construct(
        private readonly LanguageConfigRepository $config,
        private readonly InternalRecipients $internal,
        private readonly RequestContext $context,
        private readonly Router $router
    ) {
    }

    public function forMessage(Email $message): string
    {
        $locale = $this->decide($message);

        $locale = (string) Hooks::filter('translator_email_locale', $locale, $message);
        $locale = Locales::normalize(trim($locale));

        return $this->config->isEnabled($locale) ? $locale : '';
    }

    private function decide(Email $message): string
    {
        if ($message->getHeaders()->has(self::HEADER)) {
            return trim($message->getHeaders()->get(self::HEADER)->getBodyAsString());
        }

        $decided = null;
        $visitor = null;

        foreach ($message->getTo() as $recipient) {
            $address = strtolower($recipient->getAddress());
            $locale  = $this->profileLocale($address);

            if ($locale === '' && ! $this->internal->isInternal($address)) {
                $visitor ??= $this->visitorLocale($message);
                $locale = $visitor;
            }

            if ($decided !== null && $decided !== $locale) {
                return '';
            }

            $decided = $locale;
        }

        return (string) $decided;
    }

    private function profileLocale(string $address): string
    {
        $user = User::findByEmail($address);

        if ($user === null) {
            return '';
        }

        $chosen = Locales::normalize((string) $user->getPreference('locale'));

        return $this->config->isEnabled($chosen) ? $chosen : '';
    }

    /**
     * The language the person who caused this email was reading.
     */
    private function visitorLocale(Email $message): string
    {
        $remembered = Locales::normalize(trim((string) Hooks::filter('translator_email_visitor_locale', '', $message)));

        if ($this->config->isEnabled($remembered)) {
            return $remembered;
        }

        if ($this->context->isTranslated()) {
            return $this->context->current();
        }

        // A form posts to an address with no language in it, so the page it was posted from says which.
        $request = app()->bound('request') ? app('request') : null;

        if (! $request instanceof Request) {
            return '';
        }

        $referer = (string) $request->headers->get('Referer', '');
        $host    = parse_url($referer, PHP_URL_HOST);

        if (! is_string($host) || strcasecmp($host, $request->getHost()) !== 0) {
            return '';
        }

        return $this->router->detect((string) parse_url($referer, PHP_URL_PATH))['locale'] ?? '';
    }
}
