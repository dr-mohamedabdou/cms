<?php

declare(strict_types=1);

namespace CmsUniversity\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\FieldDefinition;

/**
 * The university/programme_finder block (ADR-043): programmes by title, with
 * a form sent by GET (text or programme code, faculty or department, level,
 * study mode and language), so it needs no script; paged.
 */
final class ProgrammeFinderBlock implements BlockTypeInterface
{
    public const string NAME = 'university/programme_finder';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'university.block.programme_finder';
    }

    public function version(): int
    {
        return 1;
    }

    public function attributes(): array
    {
        return [
            new FieldDefinition('unit', 'text', ['en' => 'Faculty or department', 'ar' => 'الكلية أو القسم'], ['en' => 'Its slug, such as "engineering": only its programmes and those of the units under it. Leave empty for all.', 'ar' => 'اسمه اللطيف، مثل «الهندسة»: برامجه وبرامج الوحدات التابعة له فقط. اتركه فارغًا لعرض الكل.'], ['max_length' => 191], false),
            new FieldDefinition('count', 'number', ['en' => 'Programmes per page', 'ar' => 'عدد البرامج في الصفحة'], ['en' => '5 to 50.', 'ar' => 'من 5 إلى 50.'], ['integer' => true, 'min' => 5, 'max' => 50], false),
        ];
    }

    public function children(): ?array
    {
        return null;
    }

    public function childLimits(): array
    {
        return [0, 1];
    }

    public function parents(): ?array
    {
        return null;
    }

    public function validate(array $attrs): array
    {
        return [];
    }

    public function template(): string
    {
        return '@university/blocks/programme_finder.html.twig';
    }
}
