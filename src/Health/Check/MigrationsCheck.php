<?php

declare(strict_types=1);

namespace Cms\Health\Check;

use Cms\Database\Migrations\MigrationSource;
use Cms\Database\Migrations\Migrator;
use Cms\Health\CheckResult;
use Cms\Health\HealthCheckInterface;

/**
 * Migrations that have not been run: a failure for the core, a warning for
 * plugins (their upgrade runs from the Extensions screen).
 *
 * @internal
 */
final readonly class MigrationsCheck implements HealthCheckInterface
{
    public function __construct(private Migrator $migrator) {}

    public function name(): string
    {
        return 'migrations';
    }

    public function check(): CheckResult
    {
        $pending = $this->migrator->pending();
        if ($pending === []) {
            return CheckResult::ok($this->name(), 'ok', [], 0);
        }
        $core = count(array_filter($pending, static fn(array $migration): bool => $migration['source'] === MigrationSource::CORE));

        return $core > 0
            ? CheckResult::fail($this->name(), 'pending', ['count' => count($pending)], count($pending))
            : CheckResult::warn($this->name(), 'pending', ['count' => count($pending)], count($pending));
    }
}
