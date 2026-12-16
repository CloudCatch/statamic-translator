<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Mail;

use CloudCatch\StatamicTranslator\Support\Hooks;
use Statamic\Facades\Form;
use Statamic\Facades\User;

/**
 * Whether an address belongs to the site's own people rather than to a visitor.
 *
 * A contact form's notification goes to the team, who read the site's language, while the
 * confirmation to the person who filled it in should arrive in the language they were reading.
 * The page the visitor was on says nothing about the team, so a team address never inherits it.
 */
final class InternalRecipients
{
    /** @var string[]|null */
    private ?array $addresses = null;

    public function isInternal(string $address): bool
    {
        $address = strtolower(trim($address));

        if ($address === '') {
            return false;
        }

        if (in_array($address, $this->known(), true) || User::findByEmail($address) !== null) {
            return true;
        }

        /**
         * Filter whether an address belongs to the site's own people.
         *
         * @param  bool  $internal  Whether it does.
         * @param  string  $address  Lower-cased address.
         */
        return (bool) Hooks::filter('translator_internal_recipient', false, $address);
    }

    /**
     * The sender's address, and every fixed address a form notifies.
     *
     * @return string[]
     */
    private function known(): array
    {
        if ($this->addresses !== null) {
            return $this->addresses;
        }

        $known = [strtolower((string) config('mail.from.address'))];

        foreach (Form::all() as $form) {
            foreach ((array) $form->email() as $email) {
                // A templated address (`{{ email }}`) is the visitor's, which is the opposite of internal.
                foreach (['to', 'cc', 'bcc', 'reply_to', 'from'] as $field) {
                    foreach (explode(',', (string) ($email[$field] ?? '')) as $part) {
                        $part = strtolower(trim($part));

                        if ($part !== '' && ! str_contains($part, '{')) {
                            $known[] = $part;
                        }
                    }
                }
            }
        }

        return $this->addresses = array_values(array_filter(array_unique($known)));
    }
}
