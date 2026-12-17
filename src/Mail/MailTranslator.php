<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Mail;

use CloudCatch\StatamicTranslator\Contracts\Logger;
use CloudCatch\StatamicTranslator\HTML\LinkRewriter;
use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Translation\TranslationService;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Email;
use Throwable;

/**
 * Translates outgoing email into the language its recipient reads.
 *
 * The page pipeline is a response middleware, which nothing sent by the mailer ever passes through,
 * so a form confirmation reaches its recipient in the language the site is written in no matter
 * which language they were reading. `MessageSending` is the one event every notification goes through.
 *
 * Off unless the site turns it on, because translating mail spends translation credit on text nobody
 * has asked to read yet. Nothing here is allowed to stop an email being sent: every failure leaves
 * the message exactly as it arrived.
 *
 * - The subject is one plain string and goes through `translateStrings`, not the document pipeline,
 *   which would turn an ampersand into `&amp;`.
 * - An HTML body goes through the page pipeline, links included, so a link in an email lands on the
 *   page in the language the email was read in.
 * - A plain-text body is split into paragraphs and translated as strings, for the same escaping reason.
 *
 * Only translations the site already holds are used, so nothing in a message is sent to a provider or
 * stored. Authentication mail is never translated.
 *
 * Mail sent from a queue worker has no page behind it, so it is translated only when it names its
 * own language with the {@see RecipientLocale::HEADER} header or the recipient has a profile language.
 */
final class MailTranslator
{
    public function __construct(
        private readonly LanguageConfigRepository $config,
        private readonly RecipientLocale $recipients,
        private readonly TranslationService $service,
        private readonly LinkRewriter $links,
        private readonly Logger $logger
    ) {}

    public function handle(MessageSending $event): void
    {
        $message = $event->message;

        // The header is for us alone, whatever happens next.
        $named = $message->getHeaders()->has(RecipientLocale::HEADER);

        try {
            $this->translate($message, $event->data);
        } catch (Throwable $e) {
            $this->logger->error('mail translation failed; sending the source', ['error' => $e->getMessage()]);
        } finally {
            if ($named) {
                $message->getHeaders()->remove(RecipientLocale::HEADER);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function translate(Email $message, array $data): void
    {
        $settings = $this->config->all();

        if (! $settings['translate_email'] || $settings['enabled'] === []) {
            return;
        }

        if ($this->isAuthentication($data)) {
            return;
        }

        /**
         * Filter whether one message is translated at all. The cheapest way to hold a single email
         * back: a receipt whose wording is a legal matter, a notification another system parses.
         */
        if (! Hooks::filter('translator_translate_email', true, $message)) {
            return;
        }

        $locale = $this->recipients->forMessage($message);

        if ($locale === '') {
            return;
        }

        // Only text the site already holds is substituted. What is unique to one message is a
        // visitor's own words or a link with a token in it, and neither goes to a provider or
        // into the translation memory.
        $this->service->fromStored(fn () => $this->apply($message, $locale));
    }

    private function apply(Email $message, string $locale): void
    {
        $subject = $message->getSubject();

        if ($subject !== null && trim($subject) !== '') {
            $message->subject($this->line($subject, $locale));
        }

        $html = $message->getHtmlBody();

        if (is_string($html) && trim($html) !== '') {
            $message->html($this->links->rewrite($this->service->translateHtml($html, $locale), $locale));
        }

        $text = $message->getTextBody();

        if (is_string($text) && trim($text) !== '') {
            $message->text($this->textBody($text, $locale));
        }
    }

    /**
     * Password reset, verification, invitation and sign-in mail carries a link that grants access.
     *
     * @param  array<string, mixed>  $data
     */
    private function isAuthentication(array $data): bool
    {
        $notification = $data['__laravel_notification'] ?? null;

        if (! is_string($notification)) {
            return false;
        }

        return preg_match('/password|verif|activat|invit|login|otp|token|magic/i', class_basename($notification)) === 1;
    }

    private function line(string $text, string $locale): string
    {
        return $this->service->translateStrings([$text], $locale)[$text] ?? $text;
    }

    /**
     * Paragraph by paragraph, keeping the blank lines and each paragraph's indentation: plain-text
     * mail is laid out with whitespace and nothing else.
     */
    private function textBody(string $text, string $locale): string
    {
        $parts = preg_split('/(\R{2,})/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        if (! is_array($parts)) {
            return $text;
        }

        $paragraphs = [];

        for ($i = 0, $n = count($parts); $i < $n; $i += 2) {
            $core = trim($parts[$i]);

            if ($core !== '') {
                $paragraphs[$core] = $core;
            }
        }

        $map = $this->service->translateStrings(array_values($paragraphs), $locale);

        for ($i = 0, $n = count($parts); $i < $n; $i += 2) {
            if (preg_match('/^(\s*)(.*?)(\s*)$/us', $parts[$i], $m) && $m[2] !== '' && isset($map[$m[2]])) {
                $parts[$i] = $m[1].$map[$m[2]].$m[3];
            }
        }

        return $this->localizeUrls(implode('', $parts), $locale);
    }

    /**
     * Each URL on its own, since there is no markup to walk. Trailing punctuation is put back: a URL at
     * the end of a sentence ends at the sentence, not at the full stop.
     */
    private function localizeUrls(string $text, string $locale): string
    {
        $localized = preg_replace_callback(
            '~https?://[^\s<>"\']+~i',
            function (array $m) use ($locale): string {
                $url = $m[0];
                $tail = '';

                if (preg_match('/[.,;:!?)\]]+$/', $url, $trailing)) {
                    $tail = $trailing[0];
                    $url = substr($url, 0, -strlen($tail));
                }

                return $this->links->translateUrl($url, $locale).$tail;
            },
            $text
        );

        return is_string($localized) ? $localized : $text;
    }
}
