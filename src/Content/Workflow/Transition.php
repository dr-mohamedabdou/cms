<?php

declare(strict_types=1);

namespace Cms\Content\Workflow;

/**
 * One workflow transition.
 */
final readonly class Transition
{
    public const string EDIT = 'edit';
    public const string PUBLISH = 'publish';

    /**
     * @param list<string> $from
     */
    public function __construct(
        public string $key,
        public array $from,
        public string $to,
        public string $requires,
        public bool $commentRequired,
    ) {}
}
