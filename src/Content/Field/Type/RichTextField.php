<?php

declare(strict_types=1);

namespace Cms\Content\Field\Type;

use Cms\Content\Markup\InlineMarkup;
use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Validation\ValidationException;

/**
 * Text with inline markup (ADR-025): bold, italic, links and line breaks.
 * Stored as the markup source; rendered with the `inline_markup` filter.
 * Config: max_length (1 to 65000, default 20000), rows (2 to 30).
 */
final class RichTextField extends AbstractFieldType
{
    public function __construct(private readonly InlineMarkup $markup) {}

    public function name(): string
    {
        return 'rich_text';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        $value = self::string($input);
        self::assertPrintable($value, true);
        if (mb_strlen($value) > self::intConfig($field->config, 'max_length', 20000)) {
            throw ValidationException::single('', 'validation.too_long');
        }
        if ($this->markup->invalidTargets($value) !== []) {
            throw ValidationException::single('', 'validation.content.link_target');
        }

        return $value;
    }

    public function validateConfig(array $config): array
    {
        $errors = [];
        self::checkInt($config, 'max_length', 1, 65000, $errors);
        self::checkInt($config, 'rows', 2, 30, $errors);

        return $errors;
    }
}
