<?php

declare(strict_types=1);

namespace Cms\Install\Requirements;

/**
 * One requirement check. "label" and "message" are translation keys; parameters
 * fill their placeholders.
 */
final readonly class RequirementResult
{
    /**
     * @param array<string, string> $parameters
     */
    public function __construct(
        public string $id,
        public RequirementStatus $status,
        public string $label,
        public string $message,
        public array $parameters = [],
    ) {}
}
