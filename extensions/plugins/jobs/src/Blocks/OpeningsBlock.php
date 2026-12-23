<?php

declare(strict_types=1);

namespace CmsJobs\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\FieldDefinition;

/**
 * The jobs/openings block: open vacancies, closing soonest first.
 */
final class OpeningsBlock implements BlockTypeInterface
{
    public function name(): string
    {
        return 'jobs/openings';
    }

    public function label(): string
    {
        return 'jobs.block.openings';
    }

    public function version(): int
    {
        return 1;
    }

    public function attributes(): array
    {
        return [
            new FieldDefinition('count', 'number', ['en' => 'How many', 'ar' => 'العدد'], ['en' => '1 to 20.', 'ar' => 'من 1 إلى 20.'], ['integer' => true, 'min' => 1, 'max' => 20], true),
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
        return '@jobs/blocks/openings.html.twig';
    }
}
