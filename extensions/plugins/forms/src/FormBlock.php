<?php

declare(strict_types=1);

namespace CmsForms;

use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\FieldDefinition;

/**
 * The forms/form block: shows a form on a page. It stores the form's UUID;
 * on a page in another language it shows that form's translation.
 */
final class FormBlock implements BlockTypeInterface
{
    public function name(): string
    {
        return 'forms/form';
    }

    public function label(): string
    {
        return 'forms.block';
    }

    public function version(): int
    {
        return 1;
    }

    public function attributes(): array
    {
        return [
            new FieldDefinition(
                'form',
                'forms/form',
                ['en' => 'Form', 'ar' => 'النموذج'],
                ['en' => 'On a page in another language, the form\'s translation in that language is shown.', 'ar' => 'في صفحة بلغة أخرى تظهر ترجمة النموذج بتلك اللغة.'],
                [],
                true,
            ),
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
        return '@forms/blocks/form.html.twig';
    }
}
