<?php
declare(strict_types=1);

namespace Localepro\Statamic\Support;

/**
 * What the current request is, as far as translation is concerned.
 *
 * Set by the locale middleware and read everywhere else, so no other class has
 * to re-parse the URL to learn which language a visitor asked for.
 */
final class RequestContext
{
    private ?string $locale = null;
    private string $originalPath = '/';

    public function enter(string $locale, string $originalPath): void
    {
        $this->locale       = $locale;
        $this->originalPath = $originalPath;
    }

    public function reset(): void
    {
        $this->locale       = null;
        $this->originalPath = '/';
    }

    /**
     * The target language, or null when the request is in the source language.
     */
    public function locale(): ?string
    {
        return $this->locale;
    }

    public function isTranslated(): bool
    {
        return $this->locale !== null;
    }

    /**
     * The path as the visitor requested it, language segment included.
     */
    public function originalPath(): string
    {
        return $this->originalPath;
    }
}
