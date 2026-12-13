<?php

declare(strict_types=1);

namespace Cms\Content\Pattern;

/**
 * A block pattern (ADR-032): blocks inserted into the editor as a copy.
 * `id` is "reusable:{uuid}", "theme:{key}" or "plugin:{slug}.{key}".
 */
final readonly class BlockPattern
{
    public const string SOURCE_REUSABLE = 'reusable';
    public const string SOURCE_THEME = 'theme';
    public const string SOURCE_PLUGIN = 'plugin';

    /**
     * @param list<array<mixed>> $blocks stored-shape blocks ({type, attrs, children})
     */
    public function __construct(
        public string $id,
        public string $title,
        public string $source,
        public array $blocks,
    ) {}

    /**
     * @param list<array<mixed>> $blocks
     */
    public function withBlocks(array $blocks): self
    {
        return new self($this->id, $this->title, $this->source, $blocks);
    }
}
