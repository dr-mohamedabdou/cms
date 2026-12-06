<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Content;

use Cms\Content\Block\BlockTreeNormalizer;
use Cms\Content\Block\BlockTypeRegistry;
use Cms\Content\Block\Type;
use Cms\Content\Field\FieldNormalizer;
use Cms\Content\Field\FieldTypeRegistry;
use Cms\Content\Field\Type as FieldType;
use Cms\Content\Markup\InlineMarkup;
use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Validation\ValidationException;

/**
 * Registries with the core field and block types. The relation type is a
 * stand-in that accepts UUIDs, since the real one reads the database.
 */
final class ContentFixtures
{
    public static function fields(): FieldTypeRegistry
    {
        $markup = new InlineMarkup();

        return new FieldTypeRegistry([
            new FieldType\TextField(),
            new FieldType\TextareaField(),
            new FieldType\RichTextField($markup),
            new FieldType\NumberField(),
            new FieldType\BooleanField(),
            new FieldType\DateField(),
            new FieldType\DateTimeField(),
            new FieldType\SelectField(),
            new FieldType\MultiSelectField(),
            new FieldType\LinkField(),
            new FieldType\ColorField(),
            new FieldType\GroupField(),
            new FieldType\RepeaterField(),
            new class extends FieldType\AbstractFieldType {
                public function name(): string
                {
                    return 'relation';
                }

                public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
                {
                    $values = array_values(array_filter(is_array($input) ? $input : [$input], static fn(mixed $v): bool => is_string($v) && $v !== ''));
                    foreach ($values as $value) {
                        if (!is_string($value) || preg_match('/^[0-9a-f-]{36}$/D', $value) !== 1) {
                            throw ValidationException::single('', 'validation.content.relation');
                        }
                    }

                    return $values;
                }
            },
        ]);
    }

    public static function blocks(): BlockTypeRegistry
    {
        return new BlockTypeRegistry([
            new Type\ParagraphBlock(),
            new Type\HeadingBlock(),
            new Type\ListBlock(),
            new Type\QuoteBlock(),
            new Type\TableBlock(),
            new Type\ButtonBlock(),
            new Type\SeparatorBlock(),
            new Type\ColumnsBlock(),
            new Type\ColumnBlock(),
            new Type\EmbedBlock(),
            new Type\ReusableBlockReference(),
        ]);
    }

    public static function normalizer(): FieldNormalizer
    {
        return new FieldNormalizer(self::fields());
    }

    public static function blockNormalizer(): BlockTreeNormalizer
    {
        return new BlockTreeNormalizer(self::blocks(), self::normalizer());
    }
}
