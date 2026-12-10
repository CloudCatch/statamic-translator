<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Tests\Feature;

use CloudCatch\StatamicTranslator\Language\LanguageConfigRepository;
use CloudCatch\StatamicTranslator\Routing\ExcludedPaths;
use CloudCatch\StatamicTranslator\Routing\ExclusionSubject;
use CloudCatch\StatamicTranslator\Routing\SubjectResolver;
use CloudCatch\StatamicTranslator\Tests\Support\Options;
use CloudCatch\StatamicTranslator\Tests\TestCase;

/**
 * Whole sections of a site kept out of translation by their address.
 */
final class ExcludedPathsTest extends TestCase
{
    private LanguageConfigRepository $config;

    protected function setUp(): void
    {
        parent::setUp();

        $this->languages([]);
        $this->config = new LanguageConfigRepository();
    }

    /** @param array<int, array<string, mixed>> $rules */
    private function languages(array $rules): void
    {
        Options::set(['source' => 'en', 'enabled' => ['es', 'fr'], 'excluded_paths' => $rules]);
        $this->config = new LanguageConfigRepository();
    }

    /** @param array<string, mixed> $rule */
    private function rule(array $rule = []): array
    {
        return array_merge([
            'operator'      => 'START_WITH',
            'value'         => '/terms',
            'languages'     => [],
            'behavior'      => ExcludedPaths::NOT_FOUND,
            'hide_switcher' => false,
        ], $rule);
    }

    private function rules(?SubjectResolver $resolver = null): ExcludedPaths
    {
        return new ExcludedPaths(new LanguageConfigRepository(), $resolver ?? new FakeSubjectResolver());
    }

    // -- Matching --------------------------------------------------------------------------

    public function test_every_operator_answers_for_the_same_path(): void
    {
        $cases = [
            ['START_WITH', '/shop', true], ['START_WITH', '/blog', false],
            ['NOT_START_WITH', '/blog', true], ['NOT_START_WITH', '/shop', false],
            ['END_WITH', '/hats/', true], ['END_WITH', '/boots/', false],
            ['NOT_END_WITH', '/boots/', true], ['NOT_END_WITH', '/hats/', false],
            ['IS_EXACTLY', '/shop/hats/', true], ['IS_EXACTLY', '/shop/hats', false],
            ['NOT_IS_EXACTLY', '/shop/hats', true], ['NOT_IS_EXACTLY', '/shop/hats/', false],
            ['CONTAIN', 'hats', true], ['CONTAIN', 'boots', false],
            ['NOT_CONTAIN', 'boots', true], ['NOT_CONTAIN', 'hats', false],
            ['MATCH_REGEX', '#^/shop/[a-z]+/$#', true], ['MATCH_REGEX', '#^/blog/#', false],
        ];

        foreach ($cases as [$operator, $value, $matches]) {
            $this->languages([$this->rule(['operator' => $operator, 'value' => $value])]);

            $this->assertSame($matches, $this->rules()->matching('/shop/hats/', 'es') !== null, "{$operator} against {$value}");
        }
    }

    public function test_a_full_url_is_reduced_to_its_path(): void
    {
        $this->languages([$this->rule(['value' => '/terms'])]);

        $this->assertNotNull($this->rules()->matching('https://example.test/terms/', 'es'));
        $this->assertNotNull($this->rules()->matching('https://example.test/terms/?utm=1#top', 'es'));
    }

    public function test_a_rule_without_languages_applies_to_all_of_them(): void
    {
        $this->languages([$this->rule()]);

        $this->assertNotNull($this->rules()->matching('/terms/', 'es'));
        $this->assertNotNull($this->rules()->matching('/terms/', 'fr'));
    }

    public function test_a_rule_named_for_one_language_leaves_the_others_alone(): void
    {
        $this->languages([$this->rule(['languages' => ['fr']])]);

        $this->assertNotNull($this->rules()->matching('/terms/', 'fr'));
        $this->assertNull($this->rules()->matching('/terms/', 'es'));
    }

    public function test_the_first_matching_rule_decides(): void
    {
        $this->languages([
            $this->rule(['value' => '/shop/sale', 'behavior' => ExcludedPaths::NOT_TRANSLATED]),
            $this->rule(['value' => '/shop', 'behavior' => ExcludedPaths::NOT_FOUND]),
        ]);

        $this->assertSame(ExcludedPaths::NOT_TRANSLATED, $this->rules()->matching('/shop/sale/summer/', 'es')['behavior']);
        $this->assertSame(ExcludedPaths::NOT_FOUND, $this->rules()->matching('/shop/boots/', 'es')['behavior']);
    }

    public function test_no_rules_means_no_match(): void
    {
        $this->assertNull($this->rules()->matching('/anything/', 'es'));
    }

    public function test_serves_404_only_for_a_not_found_rule(): void
    {
        $this->languages([
            $this->rule(['value' => '/gone', 'behavior' => ExcludedPaths::NOT_FOUND]),
            $this->rule(['value' => '/kept', 'behavior' => ExcludedPaths::NOT_TRANSLATED]),
        ]);

        $this->assertTrue($this->rules()->serves404('/gone/', 'es'));
        $this->assertFalse($this->rules()->serves404('/kept/', 'es'));
        $this->assertFalse($this->rules()->serves404('/open/', 'es'));
    }

    // -- What is allowed to be stored ------------------------------------------------------

    public function test_a_rule_without_a_path_is_not_stored(): void
    {
        $this->config->save(['excluded_paths' => [$this->rule(['value' => '  '])]]);

        $this->assertSame([], $this->config->all()['excluded_paths']);
    }

    public function test_a_pattern_that_does_not_compile_is_not_stored(): void
    {
        $this->config->save(['excluded_paths' => [$this->rule(['operator' => 'MATCH_REGEX', 'value' => '#^/shop/[a-z#'])]]);

        $this->assertSame([], $this->config->all()['excluded_paths']);
    }

    public function test_a_pattern_that_backtracks_catastrophically_is_not_stored(): void
    {
        $this->config->save(['excluded_paths' => [$this->rule(['operator' => 'MATCH_REGEX', 'value' => '#^(a+)+$#'])]]);

        $this->assertSame([], $this->config->all()['excluded_paths']);
    }

    public function test_an_operator_nobody_recognises_falls_back_to_starts_with(): void
    {
        $this->config->save(['excluded_paths' => [$this->rule(['operator' => 'SOUNDS_LIKE'])]]);

        $this->assertSame('START_WITH', $this->config->all()['excluded_paths'][0]['operator']);
    }

    public function test_a_behavior_nobody_recognises_falls_back_to_redirecting(): void
    {
        $this->config->save(['excluded_paths' => [$this->rule(['behavior' => 'explode'])]]);

        $this->assertSame(ExcludedPaths::REDIRECT, $this->config->all()['excluded_paths'][0]['behavior']);
    }

    public function test_a_language_the_site_does_not_serve_is_dropped_from_a_rule(): void
    {
        $this->config->save(['excluded_paths' => [$this->rule(['languages' => ['fr', 'de']])]]);

        $this->assertSame(['fr'], $this->config->all()['excluded_paths'][0]['languages']);
    }

    public function test_something_that_is_not_a_rule_at_all_is_dropped(): void
    {
        $this->config->save(['excluded_paths' => ['nonsense', 42]]);

        $this->assertSame([], $this->config->all()['excluded_paths']);
    }

    public function test_a_rule_without_a_kind_is_stored_as_a_path_rule(): void
    {
        $this->config->save(['excluded_paths' => [$this->rule()]]);

        $stored = $this->config->all()['excluded_paths'][0];

        $this->assertSame(ExcludedPaths::KIND_PATH, $stored['kind']);
        $this->assertArrayNotHasKey('include_archive', $stored);
    }

    public function test_include_archive_is_stripped_from_a_path_rule(): void
    {
        $this->config->save(['excluded_paths' => [$this->rule(['include_archive' => true])]]);

        $this->assertArrayNotHasKey('include_archive', $this->config->all()['excluded_paths'][0]);
    }

    public function test_an_unknown_collection_handle_is_kept(): void
    {
        // An addon switched off for an afternoon must not delete the rule.
        $this->config->save(['excluded_paths' => [$this->rule(['kind' => ExcludedPaths::KIND_COLLECTION, 'value' => 'products'])]]);

        $stored = $this->config->all()['excluded_paths'][0];

        $this->assertSame(ExcludedPaths::KIND_COLLECTION, $stored['kind']);
        $this->assertSame('products', $stored['value']);
        $this->assertFalse($stored['include_archive']);
    }

    // -- Collections and taxonomies --------------------------------------------------------

    private function collectionRule(bool $archive = false, string $behavior = ExcludedPaths::NOT_FOUND): void
    {
        $this->languages([$this->rule([
            'kind' => ExcludedPaths::KIND_COLLECTION, 'value' => 'products', 'include_archive' => $archive, 'behavior' => $behavior,
        ])]);
    }

    public function test_a_collection_rule_matches_an_entry_and_not_its_index(): void
    {
        $this->collectionRule();

        $resolver = new FakeSubjectResolver([
            '/shop/hat'  => ExclusionSubject::forEntry('products', '/shop/hat'),
            '/shop'      => ExclusionSubject::forCollectionIndex('products', '/shop'),
            '/blog/post' => ExclusionSubject::forEntry('posts', '/blog/post'),
        ]);

        $this->assertNotNull($this->rules($resolver)->matching('/shop/hat', 'es'));
        $this->assertNull($this->rules($resolver)->matching('/shop', 'es'));
        $this->assertNull($this->rules($resolver)->matching('/blog/post', 'es'));
    }

    public function test_a_collection_rule_covers_the_index_when_asked(): void
    {
        $this->collectionRule(true);

        $resolver = new FakeSubjectResolver(['/shop' => ExclusionSubject::forCollectionIndex('products', '/shop')]);

        $this->assertNotNull($this->rules($resolver)->matching('/shop', 'es'));
    }

    public function test_a_taxonomy_rule_matches_a_term_and_not_its_index(): void
    {
        $this->languages([$this->rule(['kind' => ExcludedPaths::KIND_TAXONOMY, 'value' => 'topics'])]);

        $resolver = new FakeSubjectResolver([
            '/topics/php' => ExclusionSubject::forTerm('topics', '/topics/php'),
            '/topics'     => ExclusionSubject::forTaxonomyIndex('topics', '/topics'),
        ]);

        $this->assertNotNull($this->rules($resolver)->matching('/topics/php', 'es'));
        $this->assertNull($this->rules($resolver)->matching('/topics', 'es'));
    }

    public function test_a_taxonomy_rule_covers_the_index_when_asked(): void
    {
        $this->languages([$this->rule(['kind' => ExcludedPaths::KIND_TAXONOMY, 'value' => 'topics', 'include_archive' => true])]);

        $resolver = new FakeSubjectResolver(['/topics' => ExclusionSubject::forTaxonomyIndex('topics', '/topics')]);

        $this->assertNotNull($this->rules($resolver)->matching('/topics', 'es'));
    }

    public function test_a_path_rule_above_a_collection_rule_still_wins(): void
    {
        $this->languages([
            $this->rule(['value' => '/shop/sale', 'behavior' => ExcludedPaths::NOT_TRANSLATED]),
            $this->rule(['kind' => ExcludedPaths::KIND_COLLECTION, 'value' => 'products', 'behavior' => ExcludedPaths::NOT_FOUND]),
        ]);

        $resolver = new FakeSubjectResolver([
            '/shop/sale/hat' => ExclusionSubject::forEntry('products', '/shop/sale/hat'),
            '/shop/boot'     => ExclusionSubject::forEntry('products', '/shop/boot'),
        ]);

        $this->assertSame(ExcludedPaths::NOT_TRANSLATED, $this->rules($resolver)->matching('/shop/sale/hat', 'es')['behavior']);
        $this->assertSame(ExcludedPaths::NOT_FOUND, $this->rules($resolver)->matching('/shop/boot', 'es')['behavior']);
    }

    public function test_a_caller_that_knows_the_subject_can_pass_it(): void
    {
        $this->collectionRule();

        $subject = ExclusionSubject::forEntry('products', '/anywhere');

        $this->assertNotNull($this->rules()->matching('/anywhere', 'es', $subject));
        $this->assertNull($this->rules()->matching('/anywhere', 'es'));
    }
}

/**
 * Answers what a URL is from a fixed table instead of asking Statamic.
 */
final class FakeSubjectResolver extends SubjectResolver
{
    /** @param array<string, ExclusionSubject> $subjects */
    public function __construct(private readonly array $subjects = [])
    {
    }

    public function fromUrl(string $url): ExclusionSubject
    {
        $path = '/' . trim((string) parse_url($url, PHP_URL_PATH), '/');

        return $this->subjects[$path] ?? new ExclusionSubject($url);
    }
}
