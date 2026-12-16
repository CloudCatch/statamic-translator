<?php

declare(strict_types=1);

namespace CloudCatch\StatamicTranslator\Json;

/**
 * Where one value sits inside a JSON payload. Immutable: descending returns the child's position.
 */
final class JsonNode
{
    /**
     * @param  string[]  $path  Key path from the root.
     * @param  string[]  $types  Lower-case `@type` values of the enclosing object.
     */
    public function __construct(
        public readonly string $key = '',
        public readonly string $enclosing = '',
        public readonly array $path = [],
        public readonly array $types = []
    ) {}

    /**
     * A list member inherits the key its list hangs off, so `"keywords": [...]` members are keywords.
     *
     * @param  string[]  $types
     */
    public function descend(string|int $childKey, array $types = []): self
    {
        if (is_int($childKey)) {
            return $this;
        }

        return new self($childKey, $this->key, array_merge($this->path, [$childKey]), $types);
    }

    public function classify(JsonRules $rules): string
    {
        return $rules->classify($this->key, $this->path, $this->enclosing, $this->types);
    }
}
