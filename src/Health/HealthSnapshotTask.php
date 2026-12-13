<?php

declare(strict_types=1);

namespace Cms\Health;

use Cms\Contracts\Notification\Notification;
use Cms\Contracts\Notification\NotifierInterface;
use Cms\Scheduler\TaskRun;

/**
 * The hourly health snapshot (ADR-030). It is what the dashboard and the
 * management API report between live checks. Holders of system.health are
 * notified when the status turns to "fail".
 *
 * @internal
 */
final readonly class HealthSnapshotTask
{
    public function __construct(private HealthService $health, private NotifierInterface $notifier) {}

    public function __invoke(TaskRun $run): string
    {
        $previous = $this->health->snapshot();
        $report = $this->health->run();
        $this->health->saveSnapshot($report);
        $status = $report->status();
        if ($status === HealthStatus::Fail && $previous?->status() !== HealthStatus::Fail) {
            $failed = [];
            foreach ($report->checks as $check) {
                if ($check->status === HealthStatus::Fail) {
                    $failed[] = $check->name;
                }
            }
            $this->notifier->notifyPermission(
                HealthPermissions::VIEW,
                new Notification('health.failed', Notification::DANGER, ['checks' => implode(', ', $failed)], '/admin/system/health'),
            );
        }

        return 'status ' . $status->value;
    }
}
