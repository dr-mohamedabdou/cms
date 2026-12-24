<?php

declare(strict_types=1);

namespace CmsGovernment\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;

/**
 * The government/tender_details block (ADR-042): a tender's status, number,
 * dates, price of the documents, the documents and the award. On a tender's
 * page it shows that tender; when the body has none, the module puts one
 * first.
 */
final class TenderDetailsBlock implements BlockTypeInterface
{
    public const string NAME = 'government/tender_details';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'government.block.tender_details';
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
        return '@government/blocks/tender_details.html.twig';
    }
}
