<?php

declare(strict_types=1);

namespace Cms\Contracts\Content;

/**
 * A kind of block (ADR-025). A stored block is `{"type", "v", "attrs",
 * "children"}`; its attributes are fields, so they are validated and edited
 * by the field types.
 */
interface BlockTypeInterface
{
    /** Unique name, such as `paragraph`; extensions use `vendor/name`. */
    public function name(): string;

    /** Translation key of the block's name. */
    public function label(): string;

    /** Version of the attribute format, stored as `v`. */
    public function version(): int;

    /**
     * The block's attributes, as field definitions edited and validated by the field types.
     *
     * @return list<FieldDefinition>
     */
    public function attributes(): array;

    /**
     * Block types allowed as children, or null when the block has none.
     *
     * @return list<string>|null
     */
    public function children(): ?array;

    /**
     * Least and most children, when children() is not null.
     *
     * @return array{0: int<0, max>, 1: int<1, max>}
     */
    public function childLimits(): array;

    /**
     * Block types this block may sit in, or null when it may be used at the
     * top level and in any container that accepts it.
     *
     * @return list<string>|null
     */
    public function parents(): ?array;

    /**
     * Checks normalized attributes beyond what their field types check.
     *
     * @param array<string, mixed> $attrs
     *
     * @return array<string, string> attribute key => translation key; empty when valid
     */
    public function validate(array $attrs): array;

    /** Twig template that renders the block, relative to the views directory. */
    public function template(): string;
}
