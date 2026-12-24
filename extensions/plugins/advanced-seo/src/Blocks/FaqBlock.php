<?php

declare(strict_types=1);

namespace CmsAdvancedSeo\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\FieldDefinition;

/**
 * The advanced_seo/faq block (ADR-041): one question as a heading and its
 * answer. The questions of a page's FAQ blocks are described together as
 * FAQPage structured data.
 */
final class FaqBlock implements BlockTypeInterface
{
    public const string NAME = 'advanced_seo/faq';
    public const int MAX_QUESTION = 300;
    public const int MAX_ANSWER = 5000;

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'advanced-seo.block.faq';
    }

    public function version(): int
    {
        return 1;
    }

    public function attributes(): array
    {
        return [
            new FieldDefinition('question', 'text', ['en' => 'Question', 'ar' => 'السؤال'], [], ['max_length' => self::MAX_QUESTION], true),
            new FieldDefinition('answer', 'rich_text', ['en' => 'Answer', 'ar' => 'الإجابة'], ['en' => 'Bold, italic and links can be used.', 'ar' => 'يمكن استخدام الخط العريض والمائل والروابط.'], ['rows' => 5, 'max_length' => self::MAX_ANSWER], true),
            new FieldDefinition('level', 'select', ['en' => 'Heading level of the question', 'ar' => 'مستوى عنوان السؤال'], ['en' => 'Choose the level that follows the heading above the questions.', 'ar' => 'اختر المستوى الذي يلي العنوان الذي يسبق الأسئلة.'], ['options' => [
                ['value' => '2', 'label' => ['en' => 'Heading 2', 'ar' => 'عنوان 2']],
                ['value' => '3', 'label' => ['en' => 'Heading 3', 'ar' => 'عنوان 3']],
                ['value' => '4', 'label' => ['en' => 'Heading 4', 'ar' => 'عنوان 4']],
            ]], true),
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
        return '@advanced-seo/blocks/faq.html.twig';
    }
}
