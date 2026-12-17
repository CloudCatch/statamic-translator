<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Database\Tables;
use CloudCatch\StatamicTranslator\Mail\RecipientLocale;
use CloudCatch\StatamicTranslator\Support\Hooks;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;
use CloudCatch\StatamicTranslator\Translation\TranslationService;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Statamic\Facades\User;
use Symfony\Component\Mime\Email;

/**
 * Outgoing mail is read in the language of the person it is for.
 */
final class MailTranslationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->useMockProvider();
        $this->settings();
        $this->learn(['Your message', 'Thanks for writing', 'See https://localhost/about.']);
    }

    /**
     * What the site's pages have already taught it. Mail only ever uses what is stored.
     *
     * @param  string[]  $strings
     */
    private function learn(array $strings): void
    {
        $service = $this->app->make(TranslationService::class);

        foreach (['es', 'fr'] as $locale) {
            $service->translateStrings($strings, $locale);
            $service->translateHtml('<p>Thanks for writing</p>', $locale);
        }
    }

    private function settings(array $extra = []): void
    {
        Options::set(array_merge(['source' => 'en', 'enabled' => ['es', 'fr'], 'translate_email' => true], $extra));
    }

    private function send(string $to, ?string $locale = null, string $html = '<p>Thanks for writing</p>', string $text = "Thanks for writing\n\nSee https://localhost/about."): Email
    {
        $email = (new Email)->from('site@example.test')->to($to)->subject('Your message')->html($html)->text($text);

        if ($locale !== null) {
            $email->getHeaders()->addTextHeader(RecipientLocale::HEADER, $locale);
        }

        event(new MessageSending($email, []));

        return $email;
    }

    public function test_a_message_that_names_its_language_is_translated(): void
    {
        $email = $this->send('visitor@example.test', 'es');

        $this->assertSame('[es] Your message', $email->getSubject());
        $this->assertSame('<p>[es] Thanks for writing</p>', $email->getHtmlBody());
        $this->assertStringContainsString('[es] Thanks for writing', (string) $email->getTextBody());
    }

    public function test_urls_in_a_text_body_follow_the_language(): void
    {
        $text = (string) $this->send('visitor@example.test', 'es')->getTextBody();

        $this->assertStringContainsString('https://localhost/es/about', $text);
        $this->assertMatchesRegularExpression('~/es/about\.~', $text);
    }

    public function test_the_header_never_goes_out(): void
    {
        $this->assertFalse($this->send('visitor@example.test', 'es')->getHeaders()->has(RecipientLocale::HEADER));
        $this->assertFalse($this->send('visitor@example.test', 'xx')->getHeaders()->has(RecipientLocale::HEADER));
    }

    public function test_what_is_unique_to_a_message_never_reaches_a_provider_or_the_memory(): void
    {
        $before = DB::table(Tables::segments())->count();

        $email = $this->send('visitor@example.test', 'es', '<p>My name is Zebulon Quux</p>', "My name is Zebulon Quux\n\nReset: https://localhost/reset/tok3n-9f8e7d");

        $this->assertSame('<p>My name is Zebulon Quux</p>', $email->getHtmlBody());
        $this->assertStringContainsString('Zebulon Quux', (string) $email->getTextBody());
        $this->assertSame($before, DB::table(Tables::segments())->count());
        $this->assertFalse(DB::table(Tables::segments())->where('source_text', 'like', '%Zebulon%')->exists());
        $this->assertFalse(DB::table(Tables::segments())->where('source_text', 'like', '%tok3n%')->exists());
    }

    public function test_authentication_mail_is_never_translated(): void
    {
        $email = (new Email)->from('site@example.test')->to('visitor@example.test')->subject('Your message')->html('<p>Thanks for writing</p>');
        $email->getHeaders()->addTextHeader(RecipientLocale::HEADER, 'es');

        event(new MessageSending($email, ['__laravel_notification' => 'Illuminate\\Auth\\Notifications\\ResetPassword']));

        $this->assertSame('Your message', $email->getSubject());
        $this->assertSame('<p>Thanks for writing</p>', $email->getHtmlBody());
    }

    public function test_it_is_off_by_default(): void
    {
        $this->settings(['translate_email' => false]);

        $this->assertSame('Your message', $this->send('visitor@example.test', 'es')->getSubject());
    }

    public function test_an_unknown_language_leaves_the_message_alone(): void
    {
        $this->assertSame('Your message', $this->send('visitor@example.test', 'de')->getSubject());
    }

    public function test_a_visitor_gets_the_language_they_were_reading(): void
    {
        $this->withHeaders(['Referer' => 'http://localhost/fr/contact']);
        $this->app->instance('request', Request::create('/!/forms/contact', 'POST', [], [], [], ['HTTP_REFERER' => 'http://localhost/fr/contact', 'HTTP_HOST' => 'localhost']));

        $this->assertSame('[fr] Your message', $this->send('visitor@example.test')->getSubject());
    }

    public function test_a_foreign_referer_says_nothing_about_a_visitor(): void
    {
        $this->app->instance('request', Request::create('/!/forms/contact', 'POST', [], [], [], ['HTTP_REFERER' => 'http://elsewhere.test/fr/contact', 'HTTP_HOST' => 'localhost']));

        $this->assertSame('Your message', $this->send('visitor@example.test')->getSubject());
    }

    public function test_the_teams_own_address_does_not_inherit_the_visitors_language(): void
    {
        $this->app->instance('request', Request::create('/!/forms/contact', 'POST', [], [], [], ['HTTP_REFERER' => 'http://localhost/fr/contact', 'HTTP_HOST' => 'localhost']));
        config()->set('mail.from.address', 'team@example.test');

        $this->assertSame('Your message', $this->send('team@example.test')->getSubject());
    }

    public function test_a_users_profile_language_wins(): void
    {
        $user = User::make()->email('editor@example.test')->set('name', 'Ed');
        $user->setPreference('locale', 'es');
        $user->save();

        $this->assertSame('[es] Your message', $this->send('editor@example.test')->getSubject());
    }

    public function test_recipients_who_read_different_languages_get_the_source(): void
    {
        $this->app->instance('request', Request::create('/', 'POST', [], [], [], ['HTTP_REFERER' => 'http://localhost/fr/contact', 'HTTP_HOST' => 'localhost']));
        $user = User::make()->email('editor@example.test');
        $user->setPreference('locale', 'es');
        $user->save();

        $email = (new Email)->from('site@example.test')->to('editor@example.test', 'visitor@example.test')->subject('Your message')->text('Hi');
        event(new MessageSending($email, []));

        $this->assertSame('Your message', $email->getSubject());
    }

    public function test_a_failure_never_stops_the_email(): void
    {
        $this->expectsLoggedErrors = true;

        Hooks::addFilter('translator_translate_email', function () {
            throw new \RuntimeException('boom');
        });

        $email = $this->send('visitor@example.test', 'es');

        $this->assertSame('Your message', $email->getSubject());
        $this->assertFalse($email->getHeaders()->has(RecipientLocale::HEADER));
    }
}
