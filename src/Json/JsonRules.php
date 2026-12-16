<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Json;

use CloudCatch\StatamicTranslator\Support\Hooks;

/**
 * Decides what a JSON key's string value is: prose, markup, a URL, or data.
 *
 * A JSON payload is not a document. Nothing about the shape of a string says whether it is a
 * heading a visitor reads or a status slug a script compares against, and translating the second
 * breaks the client in a way that translating the first never does. So this is an allowlist by key
 * name, not a heuristic: a key nobody has vouched for is left alone.
 *
 * Keys are matched on their own name, case-insensitively, wherever they sit.
 */
final class JsonRules
{
    public const SKIP = 'skip';

    public const TEXT = 'text';

    public const HTML = 'html';

    public const URL = 'url';

    /** Keys whose value is prose a visitor reads. */
    private const TEXT_KEYS = [
        'about', 'alternatename', 'alternativeheadline', 'arialabel', 'articlesection', 'caption',
        'disambiguatingdescription', 'headline', 'jobtitle', 'keywords', 'label', 'legalname', 'name',
        'placeholder', 'question', 'slogan', 'text', 'title',
    ];

    /** Keys whose value is a fragment of HTML, which travels through the ordinary pipeline. */
    private const HTML_KEYS = ['articlebody', 'content', 'description', 'excerpt', 'html', 'rendered'];

    /** Keys holding a bag of markup under keys nobody can predict. Empty until a site names some. */
    private const HTML_CONTAINER_KEYS = [];

    /** Keys whose every string member is prose, whatever those members are called. */
    private const TEXT_CONTAINER_KEYS = ['i18n', 'l10n', 'messages', 'strings'];

    private const TEXT_PREFIXES = ['i18n_'];

    private const TEXT_SUFFIXES = ['_message', '_msg', '_label', '_placeholder'];

    /** Keys whose subtree describes a person: a person's `name` is not a phrase to translate. */
    private const PERSON_KEYS = ['author', 'authors', 'contributor', 'creator', 'editor', 'reviewedby'];

    private const PERSON_TYPES = ['person'];

    /** Keys naming an address on this site. `sameAs` is deliberately absent: it points at other sites. */
    private const URL_KEYS = ['@id', 'contenturl', 'item', 'link', 'mainentityofpage', 'permalink', 'url'];

    /** @var array<string, string[]> */
    private array $lists = [];

    /**
     * @param  string[]  $path  Key path from the root, ending with the key.
     * @param  string[]  $types  Lower-case `@type` values of the enclosing object.
     */
    public function classify(string $key, array $path = [], string $enclosing = '', array $types = []): string
    {
        $lower = strtolower($key);

        if ($this->namesAPerson($lower, $path, $types)) {
            $rule = self::SKIP;
        } elseif (in_array($lower, $this->keys(self::URL_KEYS, 'url'), true)) {
            $rule = self::URL;
        } elseif (in_array($lower, $this->keys(self::HTML_KEYS, 'html'), true)) {
            $rule = self::HTML;
        } elseif (in_array($lower, $this->keys(self::TEXT_KEYS, 'text'), true)) {
            $rule = self::TEXT;
        } elseif (in_array(strtolower($enclosing), $this->keys(self::HTML_CONTAINER_KEYS, 'html_container'), true)) {
            $rule = self::HTML;
        } elseif (in_array(strtolower($enclosing), $this->keys(self::TEXT_CONTAINER_KEYS, 'text_container'), true)) {
            $rule = self::TEXT;
        } elseif ($this->hasTextAffix($lower)) {
            $rule = self::TEXT;
        } elseif ($this->isErrorMessage($lower, $path)) {
            $rule = self::TEXT;
        } else {
            $rule = self::SKIP;
        }

        /**
         * Filter what happens to the string under one JSON key: skip, text, html or url.
         *
         * @param  string  $rule  One of the rule constants.
         * @param  string  $key  The key being classified.
         * @param  string[]  $path  Key path from the root, ending with $key.
         */
        $rule = (string) Hooks::filter('translator_json_key_rule', $rule, $key, $path);

        return in_array($rule, [self::SKIP, self::TEXT, self::HTML, self::URL], true) ? $rule : self::SKIP;
    }

    /**
     * @param  string[]  $path
     * @param  string[]  $types
     */
    private function namesAPerson(string $key, array $path, array $types): bool
    {
        if ($key !== 'name') {
            return false;
        }

        if (array_intersect($types, self::PERSON_TYPES) !== []) {
            return true;
        }

        $personKeys = $this->keys(self::PERSON_KEYS, 'person');

        foreach ($path as $segment) {
            if (in_array(strtolower((string) $segment), $personKeys, true)) {
                return true;
            }
        }

        return false;
    }

    private function hasTextAffix(string $key): bool
    {
        foreach ($this->keys(self::TEXT_PREFIXES, 'text_prefixes') as $prefix) {
            if ($prefix !== '' && str_starts_with($key, $prefix)) {
                return true;
            }
        }

        foreach ($this->keys(self::TEXT_SUFFIXES, 'text_suffixes') as $suffix) {
            if ($suffix !== '' && strlen($key) > strlen($suffix) && str_ends_with($key, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The prose field of an error envelope, not every `message`: that name is also a status slug.
     *
     * @param  string[]  $path
     */
    private function isErrorMessage(string $key, array $path): bool
    {
        return $key === 'message' && count($path) === 1;
    }

    /**
     * One rule's key list, after the site has had its say through `translator_json_{rule}_keys`.
     *
     * @param  string[]  $defaults
     * @return string[]
     */
    private function keys(array $defaults, string $rule): array
    {
        if (! isset($this->lists[$rule])) {
            $keys = (array) Hooks::filter("translator_json_{$rule}_keys", $defaults);

            $this->lists[$rule] = array_map('strtolower', array_map('strval', $keys));
        }

        return $this->lists[$rule];
    }
}
