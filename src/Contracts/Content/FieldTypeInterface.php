<?php

declare(strict_types=1);

namespace Cms\Contracts\Content;

use Cms\Contracts\Validation\ValidationException;

/**
 * A kind of field (ADR-025). Values are stored as JSON in a revision, so a
 * normalized value must be JSON-encodable. normalize() accepts both submitted
 * form input and a previously stored value, and returns the stored form.
 */
interface FieldTypeInterface
{
    /** Unique name, such as `text`; extensions use `vendor/name`. */
    public function name(): string;

    /** Translation key of the type's name, for the field group screen. */
    public function label(): string;

    /**
     * Checks and normalizes input for the field, throwing ValidationException when it is not valid.
     *
     * @throws ValidationException errors keyed by sub-path ('' for the field itself) => translation key
     */
    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed;

    /** Whether a normalized value counts as empty for the required check. */
    public function isEmpty(mixed $value): bool;

    /**
     * Values to store in the field index when the field is indexed.
     *
     * @return list<IndexValue>
     */
    public function indexValues(mixed $value, FieldDefinition $field): array;

    /**
     * Checks the type-specific settings of a field definition.
     *
     * @param array<string, mixed> $config
     *
     * @return array<string, string> config key => translation key; empty when valid
     */
    public function validateConfig(array $config): array;

    /** Twig template of the editing widget, relative to the views directory. */
    public function template(): string;
}
