<?php

declare(strict_types=1);

namespace Cms\Scheduler;

use Cms\Foundation\Application;

/**
 * Every scheduled task, from the core and active plugins.
 *
 * @internal
 */
final class TaskRegistry
{
    /** @var array<string, ScheduledTask>|null */
    private ?array $tasks = null;

    public function __construct(private readonly Application $app) {}

    /**
     * @return array<string, ScheduledTask> by name, sorted
     */
    public function all(): array
    {
        if ($this->tasks === null) {
            $this->tasks = [];
            foreach ($this->app->providersImplementing(TaskProviderInterface::class) as $provider) {
                foreach ($provider->scheduledTasks() as $task) {
                    if (isset($this->tasks[$task->name])) {
                        throw new \LogicException(sprintf('The scheduled task "%s" is defined twice.', $task->name));
                    }
                    $this->tasks[$task->name] = $task;
                }
            }
            ksort($this->tasks);
        }

        return $this->tasks;
    }

    public function find(string $name): ?ScheduledTask
    {
        return $this->all()[$name] ?? null;
    }
}
