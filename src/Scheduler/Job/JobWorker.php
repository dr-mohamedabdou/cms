<?php

declare(strict_types=1);

namespace Cms\Scheduler\Job;

use Cms\Foundation\Application;
use Cms\Scheduler\TaskRun;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Runs queued jobs until none is due or the run's budget is spent. It is the
 * scheduled task "jobs.work".
 *
 * @internal
 */
final class JobWorker
{
    /** @var array<string, class-string<JobHandlerInterface>>|null */
    private ?array $handlers = null;

    public function __construct(
        private readonly JobQueue $queue,
        private readonly Application $app,
        private readonly ContainerInterface $container,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(TaskRun $run): string
    {
        $done = 0;
        $failed = 0;
        // Leave a margin: a job that starts at the very end of the budget may overrun it.
        while ($run->remaining() > 2.0 && ($job = $this->queue->reserve()) !== null) {
            $this->runJob($job) ? $done++ : $failed++;
        }

        return sprintf('%d done, %d failed', $done, $failed);
    }

    public function runJob(Job $job): bool
    {
        try {
            $class = $this->handlers()[$job->type] ?? throw new \LogicException(sprintf('No handler for job type "%s".', $job->type));
            $handler = $this->container->get($class);
            if (!$handler instanceof JobHandlerInterface) {
                throw new \LogicException(sprintf('"%s" is not a job handler.', $class));
            }
            $this->queue->succeeded($job, $handler->handle($job->payload, $job));

            return true;
        } catch (\Throwable $e) {
            $this->logger->error('Job {job} ({type}) failed: {message}', ['job' => $job->uuid, 'type' => $job->type, 'message' => $e->getMessage(), 'exception' => $e]);
            $this->queue->failed($job, $e::class . ': ' . $e->getMessage());

            return false;
        }
    }

    /**
     * @return array<string, class-string<JobHandlerInterface>>
     */
    public function handlers(): array
    {
        if ($this->handlers === null) {
            $this->handlers = [];
            foreach ($this->app->providersImplementing(JobHandlerProviderInterface::class) as $provider) {
                $this->handlers += $provider->jobHandlers();
            }
        }

        return $this->handlers;
    }
}
