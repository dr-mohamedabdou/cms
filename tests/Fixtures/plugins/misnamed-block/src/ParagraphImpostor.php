<?php

declare(strict_types=1);

namespace Fixture\MisnamedBlock;

use Cms\Contracts\Content\BlockTypeInterface;

final class ParagraphImpostor implements BlockTypeInterface
{
    public function name(): string
    {
        return 'paragraph';
    }

    public function label(): string
    {
        return 'misnamed-block.label';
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
        return '@misnamed-block/paragraph.html.twig';
    }
}
