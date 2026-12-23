<?php

declare(strict_types=1);

namespace CmsEvents\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\FieldDefinition;

/**
 * The events/upcoming block: the next events by start date, those happening
 * now first unless the block leaves them out (future_only).
 */
final class UpcomingBlock implements BlockTypeInterface
{
    public function name(): string
    {
        return 'events/upcoming';
    }

    public function label(): string
    {
        return 'events.block.upcoming';
    }

    public function version(): int
    {
        return 1;
    }

    public function attributes(): array
    {
        return [
            new FieldDefinition('count', 'number', ['en' => 'How many', 'ar' => 'العدد'], ['en' => '1 to 12.', 'ar' => 'من 1 إلى 12.'], ['integer' => true, 'min' => 1, 'max' => 12], true),
            new FieldDefinition('future_only', 'boolean', ['en' => 'Leave out events already under way', 'ar' => 'استبعاد الفعاليات التي بدأت بالفعل'], [], [], false),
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
        return '@events/blocks/upcoming.html.twig';
    }
}
