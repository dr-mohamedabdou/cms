<?php

declare(strict_types=1);

namespace Cms\Contracts\Content;

use Cms\Contracts\Validation\ValidationException;

/**
 * What a field type may need while it normalizes a value: the language and
 * timezone of the edit, and a way to normalize nested fields (group, repeater).
 */
final readonly class FieldContext
{
    /**
     * @param \Closure(FieldDefinition, mixed, FieldContext): mixed $nested normalizes one nested field, required check included
     */
    public function __construct(
        public string $language,
        public \DateTimeZone $timezone,
        private \Closure $nested,
        public int $depth = 0,
    ) {}

    /**
     * Normalizes a nested field's input with its own field type, one level deeper.
     *
     * @throws ValidationException errors keyed by path relative to the nested field
     */
    public function normalizeNested(FieldDefinition $field, mixed $input): mixed
    {
        return ($this->nested)($field, $input, new self($this->language, $this->timezone, $this->nested, $this->depth + 1));
    }
}
