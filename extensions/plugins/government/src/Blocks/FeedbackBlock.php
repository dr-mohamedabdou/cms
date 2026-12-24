<?php

declare(strict_types=1);

namespace CmsGovernment\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;

/**
 * The government/feedback block (ADR-042): "Was this page helpful?". The
 * module adds it at the end of every service's page; placed on another
 * page, it asks about that page.
 */
final class FeedbackBlock implements BlockTypeInterface
{
    public const string NAME = 'government/feedback';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'government.block.feedback';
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
        return '@government/blocks/feedback.html.twig';
    }
}
