<?php

declare(strict_types=1);

namespace Cms\Admin\Http\System;

use Cms\Admin\Http\AdminPage;
use Cms\Foundation\Paths;
use Cms\Health\HealthService;
use Cms\Health\WebRoot\WebRootMonitor;
use Cms\Scheduler\Job\JobQueue;
use Cms\Scheduler\SchedulerLock;
use Cms\Scheduler\TaskRegistry;
use Cms\Scheduler\TaskStateRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * System → Health: the live checks, the scheduled tasks and recent jobs
 * (ADR-030). It changes no data; viewing it re-runs the web-root check.
 */
final readonly class HealthController
{
    public function __construct(
        private AdminPage $page,
        private HealthService $health,
        private TaskRegistry $tasks,
        private TaskStateRepository $states,
        private SchedulerLock $lock,
        private JobQueue $jobs,
        private Paths $paths,
        private WebRootMonitor $webRoot,
    ) {}

    public function __invoke(ServerRequestInterface $request): ResponseInterface
    {
        // Only a web request knows the document root: check it before the report (SR-09).
        $this->webRoot->observe($request, true);
        $states = $this->states->all();
        $tasks = [];
        foreach ($this->tasks->all() as $name => $task) {
            $tasks[] = ['task' => $task, 'state' => $states[$name] ?? null];
        }

        return $this->page->render($request, 'admin/system/health.html.twig', [
            'page_title' => 'health.title',
            'report' => $this->health->run(),
            'snapshot' => $this->health->snapshot(),
            'heartbeat' => $this->lock->heartbeat(),
            'tasks' => $tasks,
            'jobs' => $this->jobs->recent(20),
            'cron_path' => rtrim($this->paths->code(), '/'),
        ]);
    }
}
