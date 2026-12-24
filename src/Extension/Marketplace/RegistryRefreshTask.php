<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

use Cms\Scheduler\TaskRun;

/**
 * The daily registry refresh (ADR-044). Does nothing until a registry is
 * configured; a registry that cannot be reached keeps its last index.
 *
 * @internal
 */
final readonly class RegistryRefreshTask
{
    public function __construct(private RegistryService $registries, private RegistryConfig $config) {}

    public function __invoke(TaskRun $run): string
    {
        if ($this->config->sources() === []) {
            return 'No registry is configured.';
        }
        $lines = [];
        $failed = 0;
        foreach ($this->registries->refresh() as $name => $result) {
            if ($result instanceof RegistryIndex) {
                $lines[] = sprintf('%s: serial %d', $name, $result->serial);
            } else {
                $failed++;
                $lines[] = sprintf('%s: %s', $name, $result->getMessage());
            }
        }
        if ($failed > 0) {
            throw new \RuntimeException(implode('; ', $lines));
        }

        return implode('; ', $lines);
    }
}
