<?php

declare(strict_types=1);

namespace Cms\Health;

use Cms\Foundation\Application;
use Cms\Foundation\Paths;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs the health checks and keeps the last scheduled snapshot (ADR-030).
 * Reading health changes nothing, so it needs no authorization here: the
 * routes and the command declare who may see it.
 *
 * @internal
 */
final class HealthService
{
    /** @var list<HealthCheckInterface>|null */
    private ?array $checks = null;

    public function __construct(
        private readonly Application $app,
        private readonly ContainerInterface $container,
        private readonly Paths $paths,
        private readonly ClockInterface $clock,
        private readonly LoggerInterface $logger,
    ) {}

    public function run(): HealthReport
    {
        $results = [];
        foreach ($this->checks() as $check) {
            try {
                $results[] = $check->check();
            } catch (\Throwable $e) {
                $this->logger->error('Health check {check} failed: {message}', ['check' => $check->name(), 'message' => $e->getMessage(), 'exception' => $e]);
                $results[] = CheckResult::fail($check->name(), 'error', ['error' => mb_substr($e->getMessage(), 0, 200)]);
            }
        }

        return new HealthReport($this->clock->now(), $results);
    }

    /** The last snapshot taken by the hourly task, or null. */
    public function snapshot(): ?HealthReport
    {
        $file = $this->snapshotFile();
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? HealthReport::fromArray($data) : null;
    }

    public function saveSnapshot(HealthReport $report): void
    {
        $file = $this->snapshotFile();
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \RuntimeException('The health snapshot directory cannot be created.');
        }
        $temporary = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        if (@file_put_contents($temporary, json_encode($report->toArray(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)) === false || !@rename($temporary, $file)) {
            @unlink($temporary);

            throw new \RuntimeException('The health snapshot cannot be written.');
        }
    }

    /**
     * @return list<HealthCheckInterface>
     */
    private function checks(): array
    {
        if ($this->checks === null) {
            $this->checks = [];
            foreach ($this->app->providersImplementing(HealthCheckProviderInterface::class) as $provider) {
                foreach ($provider->healthChecks() as $class) {
                    $check = $this->container->get($class);
                    if ($check instanceof HealthCheckInterface) {
                        $this->checks[] = $check;
                    }
                }
            }
        }

        return $this->checks;
    }

    private function snapshotFile(): string
    {
        return $this->paths->storage('health/snapshot.json');
    }
}
