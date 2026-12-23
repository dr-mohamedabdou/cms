<?php

declare(strict_types=1);

namespace Cms\Contracts\Content;

/**
 * One queryable value of an indexed field (content_field_index). Exactly one
 * of the values is set.
 */
final readonly class IndexValue
{
    private function __construct(
        public ?string $string = null,
        public int|float|null $number = null,
        public ?\DateTimeImmutable $datetime = null,
        public ?string $reference = null,
    ) {}

    /** A text value. */
    public static function string(string $value): self
    {
        return new self(string: mb_substr($value, 0, 191));
    }

    /** A numeric value. */
    public static function number(int|float $value): self
    {
        return new self(number: $value);
    }

    /** A date and time, stored in UTC. */
    public static function datetime(\DateTimeImmutable $value): self
    {
        return new self(datetime: $value);
    }

    /**
     * A reference to another item or media file, by UUID.
     *
     * @param string $uuid a content item UUID (RFC 4122 text form)
     */
    public static function reference(string $uuid): self
    {
        return new self(reference: $uuid);
    }
}
