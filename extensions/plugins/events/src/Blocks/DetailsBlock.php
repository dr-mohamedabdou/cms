<?php

declare(strict_types=1);

namespace CmsEvents\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;

/**
 * The events/details block: an event's when, where, links and "add to
 * calendar". On an event's page it shows that event, wherever the editor
 * placed it; when the body has none, the module puts one first.
 */
final class DetailsBlock implements BlockTypeInterface
{
    public const string NAME = 'events/details';

    public function name(): string
    {
        return 'events/details';
    }

    public function label(): string
    {
        return 'events.block.details';
    }

    public function version(): int
    {
        return 1;
    }

    public function attributes(): array
    {
        return [];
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
        return '@events/blocks/details.html.twig';
    }
}
