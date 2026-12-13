<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Content;

use Cms\Content\Item\ContentStatus;
use Cms\Content\Workflow\WorkflowService;
use Cms\Scheduler\Scheduler;
use Cms\Scheduler\TaskRun;

/**
 * Scheduled publishing runs as a scheduler task (ADR-030), as well as the
 * content:publish-scheduled command.
 */
final class ScheduledPublishingTaskTest extends ContentTestCase
{
    public function testTheSchedulerPublishesAndUnpublishesOnTime(): void
    {
        $this->clock()->set('2026-12-06 10:00:00');
        $this->actAs($this->createUser('editor@example.test', ['editor']));
        $page = $this->content()->create('page', 'en', ['title' => 'Launch', 'publish_at' => '2026-12-06T11:00', 'unpublish_at' => '2026-12-07T11:00'], new \DateTimeZone('UTC'));
        $page = $this->service(WorkflowService::class)->apply($page->uuid, 'publish');
        self::assertSame(ContentStatus::SCHEDULED, $page->status);

        $scheduler = $this->service(Scheduler::class);
        $first = $scheduler->run(30, TaskRun::CRON, null);
        self::assertSame('0 published, 0 unpublished', $first['content.publish-scheduled']['summary'] ?? null);

        $this->clock()->set('2026-12-06 11:00:30');
        $second = $scheduler->run(30, TaskRun::CRON, null);
        self::assertSame('1 published, 0 unpublished', $second['content.publish-scheduled']['summary'] ?? null);
        self::assertSame(ContentStatus::PUBLISHED, $this->content()->require($page->uuid)->status);

        $this->clock()->set('2026-12-07 11:01:00');
        $third = $scheduler->run(30, TaskRun::CRON, null);
        self::assertSame('0 published, 1 unpublished', $third['content.publish-scheduled']['summary'] ?? null);
        self::assertSame(ContentStatus::DRAFT, $this->content()->require($page->uuid)->status);
    }
}
