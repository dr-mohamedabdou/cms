<?php

declare(strict_types=1);

namespace Cms\Report;

use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Report\ReportFilter;
use Cms\Contracts\Report\ReportInterface;
use Cms\Foundation\Application;
use Psr\Log\LoggerInterface;

/**
 * The reports this site offers (ADR-036): the core's and those of active
 * plugins. A plugin report that cannot be built, or asks for a filter
 * plugins may not use, is left out and logged.
 *
 * @internal
 */
final class ReportRegistry
{
    /** @var array<string, ReportInterface|null> */
    private array $built = [];

    /** @var array<string, ReportDefinition> */
    private array $definitions = [];

    /**
     * @param list<ReportDefinition> $definitions
     */
    public function __construct(array $definitions, private readonly AuthorizerInterface $authorizer, private readonly LoggerInterface $logger)
    {
        foreach ($definitions as $definition) {
            if (isset($this->definitions[$definition->key])) {
                throw new \LogicException(sprintf('Report "%s" is defined twice.', $definition->key));
            }
            $this->definitions[$definition->key] = $definition;
        }
        uasort($this->definitions, static fn(ReportDefinition $a, ReportDefinition $b): int => [$a->plugin !== null, $a->order, $a->key] <=> [$b->plugin !== null, $b->order, $b->key]);
    }

    public static function fromProviders(Application $app): self
    {
        $definitions = [];
        foreach ($app->providersImplementing(ReportProviderInterface::class) as $provider) {
            array_push($definitions, ...$provider->reports($app));
        }

        return new self($definitions, $app->make(AuthorizerInterface::class), $app->make(LoggerInterface::class));
    }

    /**
     * Every report, the core's first.
     *
     * @return list<ReportDefinition>
     */
    public function all(): array
    {
        return array_values($this->definitions);
    }

    /**
     * The reports the current user may open.
     *
     * @return list<ReportDefinition>
     */
    public function visible(): array
    {
        return array_values(array_filter($this->definitions, fn(ReportDefinition $d): bool => $this->authorizer->isAllowed($d->permission) && $this->report($d) !== null));
    }

    public function definition(string $key): ?ReportDefinition
    {
        return $this->definitions[$key] ?? null;
    }

    /** The built report, or null when a plugin's report cannot be built. */
    public function report(ReportDefinition $definition): ?ReportInterface
    {
        if (!array_key_exists($definition->key, $this->built)) {
            try {
                $report = ($definition->factory)();
                if ($definition->plugin !== null && array_diff($report->filters(), ReportFilter::PUBLIC) !== []) {
                    throw new \LogicException('A plugin report may only use the public filters.');
                }
                if (array_diff($report->filters(), ReportFilter::ALL) !== []) {
                    throw new \LogicException('Unknown report filter.');
                }
                $this->built[$definition->key] = $report;
            } catch (\Throwable $e) {
                if ($definition->plugin === null) {
                    throw $e;
                }
                $this->logger->error('Report {report} was left out: {message}', ['report' => $definition->key, 'message' => $e->getMessage(), 'exception' => $e]);
                $this->built[$definition->key] = null;
            }
        }

        return $this->built[$definition->key];
    }
}
