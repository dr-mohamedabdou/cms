<?php

declare(strict_types=1);

namespace CmsDirectory\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;

/**
 * The directory/profile block: a person's position, department, manager
 * and the contact details the site shows, with a vCard link. On a profile
 * page it shows that person; when the body has none, the module puts one
 * first.
 */
final class ProfileBlock implements BlockTypeInterface
{
    public const string NAME = 'directory/profile';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'directory.block.profile';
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
        return '@directory/blocks/profile.html.twig';
    }
}
