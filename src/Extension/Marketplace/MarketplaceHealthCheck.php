<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

use Cms\Health\CheckResult;
use Cms\Health\HealthCheckInterface;
use Psr\Clock\ClockInterface;

/**
 * Reports installed extensions that a registry withdrew or whose signing
 * key it revoked (ADR-044): a revoked key or a high or critical advisory
 * fails, anything else warns. A registry index not accepted for 14 days
 * warns too, since withdrawals would not be seen.
 *
 * @internal
 */
final readonly class MarketplaceHealthCheck implements HealthCheckInterface
{
    public const int STALE_DAYS = 14;

    public function __construct(
        private RegistryConfig $config,
        private RegistryCatalogue $catalogue,
        private ExtensionUpdates $updates,
        private ClockInterface $clock,
    ) {}

    public function name(): string
    {
        return 'marketplace';
    }

    public function check(): CheckResult
    {
        if ($this->config->sources() === []) {
            return CheckResult::ok($this->name(), 'none');
        }
        $notices = $this->updates->notices();
        $failing = array_filter($notices, static fn(InstalledStatus $status): bool => $status->level() === 'error');
        $names = implode(', ', array_map(static fn(InstalledStatus $status): string => $status->slug . ' ' . $status->version, $notices));
        if ($failing !== []) {
            return CheckResult::fail($this->name(), 'security', ['count' => count($notices), 'extensions' => $names], count($notices));
        }
        if ($notices !== []) {
            return CheckResult::warn($this->name(), 'withdrawn', ['count' => count($notices), 'extensions' => $names], count($notices));
        }
        $stale = [];
        $limit = $this->clock->now()->getTimestamp() - self::STALE_DAYS * 86400;
        foreach ($this->config->sources() as $name => $source) {
            $index = $this->catalogue->index($name);
            if ($index === null || $index->builtAt->getTimestamp() < $limit) {
                $stale[] = $name;
            }
        }
        if ($stale !== []) {
            return CheckResult::warn($this->name(), 'stale', ['registries' => implode(', ', $stale), 'days' => self::STALE_DAYS], count($stale));
        }

        return CheckResult::ok($this->name(), 'ok', ['updates' => count($this->updates->available())], 0);
    }
}
