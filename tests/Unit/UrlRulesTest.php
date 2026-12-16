<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Unit;

use CloudCatch\StatamicTranslator\Media\UrlRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A rule is two usable addresses and a language the site serves.
 *
 * @covers \CloudCatch\StatamicTranslator\Media\UrlRules
 */
final class UrlRulesTest extends TestCase
{
    /**
     * A rule as the settings screen submits one.
     *
     * @param  string  $url  Address on the page.
     * @param  string  $replacement  Address to show instead.
     * @param  string  $locale  Locale, or '' for all.
     * @return array{url:string, locale:string, replacement:string}
     */
    private function rule(string $url, string $replacement, string $locale = ''): array
    {
        return [
            'url' => $url,
            'locale' => $locale,
            'replacement' => $replacement,
        ];
    }

    public function test_only_rules_for_languages_the_site_serves_survive(): void
    {
        $clean = UrlRules::sanitize(
            [
                $this->rule('https://cdn.example.com/a.png', 'https://cdn.example.com/a-de.png', 'de'),
                $this->rule('https://cdn.example.com/b.png', 'https://cdn.example.com/b-es.png', 'es'),
                $this->rule('https://cdn.example.com/c.png', 'https://cdn.example.com/c-all.png'),
            ],
            ['de']
        );

        $this->assertSame(
            [
                $this->rule('https://cdn.example.com/a.png', 'https://cdn.example.com/a-de.png', 'de'),
                $this->rule('https://cdn.example.com/c.png', 'https://cdn.example.com/c-all.png'),
            ],
            $clean
        );
    }

    /**
     * @return array<string, array{0:string}>
     */
    public static function unusable(): array
    {
        return [
            'script' => ['javascript:alert(1)'],
            'inline data' => ['data:image/png;base64,AAAA'],
            'a relative path' => ['images/badge.png'],
            'a file on disk' => ['file:///etc/passwd'],
            'no host' => ['https://'],
            'a space' => ['https://example.com/a b.png'],
            'markup' => ['https://example.com/"><script>'],
            'a backslash' => ['https://example.com\\@evil.test/a.png'],
            'a line break' => ["https://example.com/a.png\nhttps://evil.test"],
            'nothing' => [''],
            'far too long' => ['https://example.com/'.str_repeat('a', UrlRules::MAX_LENGTH)],
        ];
    }

    /**
     * @param  string  $address  Address.
     */
    #[DataProvider('unusable')]
    public function test_an_address_that_cannot_be_matched_or_shown_is_refused_on_either_side(string $address): void
    {
        $this->assertFalse(UrlRules::isAddress($address));

        $this->assertSame(
            [],
            UrlRules::sanitize(
                [
                    $this->rule($address, 'https://example.com/ok.png'),
                    $this->rule('https://example.com/ok.png', $address),
                ],
                ['es']
            )
        );
    }

    public function test_the_forms_an_address_is_printed_in_are_all_accepted(): void
    {
        foreach (['https://example.com/a.png', 'http://example.com/a.png', '//example.com/a.png', '/wp-content/themes/acme/a.png', 'https://example.com'] as $address) {
            $this->assertTrue(UrlRules::isAddress($address), $address);
        }
    }

    public function test_a_rule_that_changes_nothing_is_dropped(): void
    {
        $this->assertSame(
            [],
            UrlRules::sanitize([$this->rule('https://example.com/a.png', 'https://example.com/a.png')], ['es'])
        );
    }

    public function test_one_address_has_one_answer_per_language(): void
    {
        $clean = UrlRules::sanitize(
            [
                $this->rule('https://example.com/a.png', 'https://example.com/first.png', 'es'),
                $this->rule('http://EXAMPLE.com/a.png', 'https://example.com/second.png', 'es'),
                $this->rule('https://example.com/a.png', 'https://example.com/french.png', 'fr'),
                $this->rule('https://example.com/a.png', 'https://example.com/all.png'),
            ],
            ['es', 'fr']
        );

        $this->assertSame(
            ['https://example.com/first.png', 'https://example.com/french.png', 'https://example.com/all.png'],
            array_column($clean, 'replacement')
        );
    }

    public function test_two_addresses_for_one_video_are_one_rule(): void
    {
        $clean = UrlRules::sanitize(
            [
                $this->rule('https://www.youtube.com/watch?v=dQw4w9WgXcQ', 'https://youtu.be/9bZkp7q19f0', 'es'),
                $this->rule('https://youtu.be/dQw4w9WgXcQ', 'https://youtu.be/aaaaaaaaaaa', 'es'),
            ],
            ['es']
        );

        $this->assertCount(1, $clean);
    }

    public function test_an_address_copied_from_page_source_is_read_as_the_page_reads_it(): void
    {
        $clean = UrlRules::sanitize(
            [$this->rule('  https://example.com/a.png?w=1&amp;h=2 ', 'https://example.com/b.png?w=1&#038;h=2')],
            ['es']
        );

        $this->assertSame('https://example.com/a.png?w=1&h=2', $clean[0]['url']);
        $this->assertSame('https://example.com/b.png?w=1&h=2', $clean[0]['replacement']);
    }

    public function test_the_list_stops_at_its_limit(): void
    {
        $rules = [];

        for ($i = 0; $i < UrlRules::MAX_RULES + 10; $i++) {
            $rules[] = $this->rule('https://example.com/'.$i.'.png', 'https://example.com/'.$i.'-es.png');
        }

        $this->assertCount(UrlRules::MAX_RULES, UrlRules::sanitize($rules, ['es']));
    }

    public function test_anything_that_is_not_a_rule_is_skipped(): void
    {
        $this->assertSame([], UrlRules::sanitize(['https://example.com/a.png', null, ['url' => []]], ['es']));
    }

    public function test_an_address_is_keyed_without_how_it_was_fetched(): void
    {
        foreach (['https://cdn.example.com/a.png', 'http://CDN.example.com/a.png', '//cdn.example.com/a.png'] as $address) {
            $this->assertSame('//cdn.example.com/a.png', UrlRules::canonical($address, 'shop.test'), $address);
        }

        $this->assertSame('//shop.test/a.png', UrlRules::canonical('/a.png', 'shop.test'));
        $this->assertSame('//example.com/', UrlRules::canonical('https://example.com', 'shop.test'));
        $this->assertSame('//example.com/A.png', UrlRules::canonical('https://example.com/A.png', 'shop.test'), 'A path is not a host. Its case is kept.');
        $this->assertSame('', UrlRules::canonical('a.png', 'shop.test'));
        $this->assertSame('', UrlRules::canonical('/a.png', ''));
    }

    public function test_a_language_is_given_its_own_rules_and_the_ones_for_every_language(): void
    {
        $rules = UrlRules::sanitize(
            [
                $this->rule('https://cdn.example.com/a.png', 'https://cdn.example.com/a-all.png'),
                $this->rule('https://cdn.example.com/a.png', 'https://cdn.example.com/a-es.png', 'es'),
                $this->rule('https://cdn.example.com/b.png?v=2#top', 'https://cdn.example.com/b-all.png'),
                $this->rule('/theme/badge.png', '/theme/badge-fr.png', 'fr'),
                $this->rule('https://vimeo.com/76979871', 'https://vimeo.com/22439234', 'fr'),
            ],
            ['es', 'fr']
        );

        $this->assertSame(
            [
                '//cdn.example.com/a.png' => 'https://cdn.example.com/a-es.png',
                '//cdn.example.com/b.png?v=2' => 'https://cdn.example.com/b-all.png',
            ],
            UrlRules::resolve($rules, 'es', 'shop.test')
        );

        $this->assertSame(
            [
                '//shop.test/theme/badge.png' => '/theme/badge-fr.png',
                'video:vimeo:76979871' => 'https://vimeo.com/22439234',
                '//cdn.example.com/a.png' => 'https://cdn.example.com/a-all.png',
                '//cdn.example.com/b.png?v=2' => 'https://cdn.example.com/b-all.png',
            ],
            UrlRules::resolve($rules, 'fr', 'shop.test')
        );
    }
}
