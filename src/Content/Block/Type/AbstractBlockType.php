<?php

declare(strict_types=1);

namespace Cms\Content\Block\Type;

use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\FieldDefinition;

/**
 * Shared behaviour of the core block types. Attribute labels and select
 * option labels of core blocks come from the catalog:
 * `blocks.{block}.{attribute}` and `blocks.{block}.{attribute}.{value}`.
 *
 * @internal
 */
abstract class AbstractBlockType implements BlockTypeInterface
{
    /** Block types that may appear in a column. */
    public const array CONTENT_BLOCKS = ['paragraph', 'heading', 'list', 'quote', 'table', 'button', 'separator', 'embed', 'reusable_block', 'image', 'gallery', 'file', 'html'];

    public function label(): string
    {
        return 'blocks.' . $this->name();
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
        return 'content/blocks/' . $this->name() . '.html.twig';
    }

    /**
     * @param array<string, mixed> $config
     */
    protected static function field(string $key, string $type, bool $required = false, array $config = []): FieldDefinition
    {
        return new FieldDefinition($key, $type, [], [], $config, $required);
    }

    /**
     * Select options whose labels come from the catalog.
     *
     * @param list<string> $values
     *
     * @return array{options: list<array{value: string, label: array<string, string>}>}
     */
    protected static function options(array $values): array
    {
        return ['options' => array_map(static fn(string $v): array => ['value' => $v, 'label' => []], $values)];
    }
}
