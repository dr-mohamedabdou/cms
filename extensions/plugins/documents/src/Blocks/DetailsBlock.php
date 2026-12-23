<?php

declare(strict_types=1);

namespace CmsDocuments\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;

/**
 * The documents/details block: a document's download, reference, issue
 * date, version, status, replacement and the documents it replaced. On a
 * document's page it shows that document; when the body has none, the
 * module puts one first.
 */
final class DetailsBlock implements BlockTypeInterface
{
    public const string NAME = 'documents/details';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'documents.block.details';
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
        return '@documents/blocks/details.html.twig';
    }
}
