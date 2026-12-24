<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

/**
 * Why a version was withdrawn, with an optional security advisory.
 *
 * @internal
 */
final readonly class Yank
{
    public const array SEVERITIES = ['low', 'medium', 'high', 'critical'];

    /**
     * @param array<string, string> $advisory locale => text; empty without an advisory
     */
    public function __construct(
        public string $reason,
        public ?string $severity,
        public array $advisory,
        public ?string $fixedIn,
    ) {}

    /** Whether this is a security advisory (it has a severity). */
    public function isSecurity(): bool
    {
        return $this->severity !== null;
    }

    public function text(string $locale): string
    {
        return $this->advisory[$locale] ?? $this->advisory['en'] ?? $this->reason;
    }
}
