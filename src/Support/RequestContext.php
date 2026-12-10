<?php
declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Support;

use CloudCatch\StatamicTranslator\Dto\LanguageVersion;

/**
 * What the current request is, as far as translation is concerned.
 *
 * Set by the locale middleware and read everywhere else, so no other class has
 * to re-parse the URL to learn which language a visitor asked for.
 */
final class RequestContext
{
    private string $sourceLocale = 'en';

    /** @var string[] */
    private array $enabled = [];

    private ?string $currentLocale = null;
    private ?LanguageVersion $version = null;
    private bool $translateOutput = false;
    private bool $hideSwitcher = false;
    private bool $sourceText = false;
    private string $originalPath = '/';
    private string $sourceUrl = '';
    private string $ownUrl = '';
    private bool $handwritten = false;

    /**
     * @param string[] $enabled
     */
    public function configure(string $source, array $enabled): void
    {
        $this->sourceLocale = $source;
        $this->enabled      = $enabled;
    }

    public function source(): string
    {
        return $this->sourceLocale;
    }

    /**
     * @return string[]
     */
    public function enabled(): array
    {
        return $this->enabled;
    }

    public function setCurrentLocale(?string $locale): void
    {
        $this->currentLocale = $locale;
    }

    /**
     * The language being served: the target when one was asked for, else the source.
     */
    public function current(): string
    {
        return $this->currentLocale ?? $this->sourceLocale;
    }

    public function isTranslated(): bool
    {
        return $this->currentLocale !== null && $this->currentLocale !== $this->sourceLocale;
    }

    public function setVersion(?LanguageVersion $version): void
    {
        $this->version = $version;
    }

    public function version(): ?LanguageVersion
    {
        return $this->version;
    }

    public function setTranslateOutput(bool $translate): void
    {
        $this->translateOutput = $translate;
    }

    /**
     * Whether the finished page should go through the translator.
     *
     * A page already written in the target language is only localised structurally.
     */
    public function shouldTranslateOutput(): bool
    {
        return $this->translateOutput;
    }

    public function setHideSwitcher(bool $hide): void
    {
        $this->hideSwitcher = $hide;
    }

    public function hideSwitcher(): bool
    {
        return $this->hideSwitcher;
    }

    public function setServesSourceText(bool $sourceText): void
    {
        $this->sourceText = $sourceText;
    }

    /**
     * Whether this page is reachable under the language prefix but written in the source language.
     */
    public function servesSourceText(): bool
    {
        return $this->sourceText;
    }

    public function setOriginalPath(string $path): void
    {
        $this->originalPath = $path;
    }

    /**
     * The path as the visitor requested it, language segment included.
     */
    public function originalPath(): string
    {
        return $this->originalPath;
    }

    /**
     * The address of this request in the source language, language segment removed.
     */
    public function setSourceUrl(string $url): void
    {
        $this->sourceUrl = $url;
    }

    public function sourceUrl(): string
    {
        return $this->sourceUrl !== '' ? $this->sourceUrl : url('/');
    }

    /**
     * Mark the request as a page that lives on a Statamic site of its own: a hand-written page on
     * its own domain, which is not a translation of anything and has its own address.
     */
    public function setOwnUrl(string $url): void
    {
        $this->ownUrl = $url;
    }

    /**
     * The address of the page in its own language when that is a site of its own, or ''.
     */
    public function ownUrl(): string
    {
        return $this->ownUrl;
    }

    /**
     * Mark the page as one somebody wrote for this language, served as written.
     */
    public function setHandwritten(bool $handwritten): void
    {
        $this->handwritten = $handwritten;
    }

    public function isHandwritten(): bool
    {
        return $this->handwritten;
    }

    public function reset(): void
    {
        $this->handwritten     = false;
        $this->ownUrl          = '';
        $this->sourceUrl       = '';
        $this->currentLocale   = null;
        $this->version         = null;
        $this->translateOutput = false;
        $this->hideSwitcher    = false;
        $this->sourceText      = false;
        $this->originalPath    = '/';
    }
}
