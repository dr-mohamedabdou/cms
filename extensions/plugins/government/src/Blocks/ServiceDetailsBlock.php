<?php

declare(strict_types=1);

namespace CmsGovernment\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;

/**
 * The government/service_details block (ADR-042): a service's code, audience,
 * steps, required documents, fees, processing time, channels, "Apply online"
 * link and contacts. On a service's page it shows that service; when the
 * body has none, the module puts one first.
 */
final class ServiceDetailsBlock implements BlockTypeInterface
{
    public const string NAME = 'government/service_details';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'government.block.service_details';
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
        return '@government/blocks/service_details.html.twig';
    }
}
