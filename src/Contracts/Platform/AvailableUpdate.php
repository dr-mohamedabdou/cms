<?php

declare(strict_types=1);

namespace Cms\Contracts\Platform;

/**
 * An update a provider offers for a component.
 *
 * @experimental Shape may change until the update pipeline lands (Phase 11).
 */
final readonly class AvailableUpdate
{
    public function __construct(
        public string $component,
        public string $version,
        public string $channel = 'stable',
        public bool $security = false,
    ) {}
}
