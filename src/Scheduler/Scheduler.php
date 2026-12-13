<?php

declare(strict_types=1);

namespace Cms\Scheduler;

use Cms\Contracts\Auth\Actor;
use Cms\Security\ActorContext;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs the scheduled tasks that are due (ADR-030). Called by
 * `bin/cms schedule:run` from cron and by the pseudo-cron after a response.
 * Tasks run as the system actor, one run at a time, within a time budget:
 * a task that does not start before the budget ends runs next time.
 *
 * @internal
 */
final readonly class Scheduler
{
    public function __construct(
        private TaskRegistry $tasks,
        private TaskStateRepository $states,
        private SchedulerLock $lock,
        private ContainerInterface $container,
        private ActorContext $actors,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param list<string>|null $only task names to run whether or not they are due
     *
     * @return array<string, array{status: string, summary: ?string, error: ?string}>|null null when another run holds the lock
     */
    public function run(int $budgetSeconds, string $trigger, ?array $only = null): ?array
    {
        if (!$this->lock->acquire()) {
            return null;
        }
        try {
            $start = $this->clock->now();
            $this->lock->beat($start, $trigger);
            $deadline = microtime(true) + max(1, $budgetSeconds);
            $states = $this->states->all();
            $results = [];
            foreach ($this->tasks->all() as $name => $task) {
                $state = $states[$name] ?? null;
                $due = $only === null ? ($state?->nextRunAt === null || $state->nextRunAt <= $this->clock->now()) : in_array($name, $only, true);
                if (!$due) {
                    continue;
                }
                if (microtime(true) >= $deadline) {
                    break;
                }
                $results[$name] = $this->runTask($task, new TaskRun($this->clock->now(), $deadline, $trigger));
            }

            return $results;
        } finally {
            $this->lock->release();
        }
    }

    /**
     * @return array{status: string, summary: ?string, error: ?string}
     */
    private function runTask(ScheduledTask $task, TaskRun $run): array
    {
        $this->states->started($task->name, $run->now);
        $summary = null;
        $error = null;
        try {
            [$class, $method] = $task->handler;
            $handler = $this->container->get($class);
            if (!is_object($handler) || !method_exists($handler, $method)) {
                throw new \LogicException(sprintf('The handler of task "%s" does not exist.', $task->name));
            }
            $result = $this->actors->runAs(Actor::system('scheduler'), static fn(): mixed => $handler->{$method}($run, ...$task->arguments));
            $summary = is_string($result) ? $result : null;
        } catch (\Throwable $e) {
            $error = $e::class . ': ' . $e->getMessage();
            $this->logger->error('Scheduled task {task} failed: {message}', ['task' => $task->name, 'message' => $e->getMessage(), 'exception' => $e]);
        }
        $now = $this->clock->now();
        $this->states->finished($task->name, $now, $task->frequency->next($now, $task->at), $summary, $error);

        return ['status' => $error === null ? 'succeeded' : 'failed', 'summary' => $summary, 'error' => $error];
    }
}
