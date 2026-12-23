<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Scheduler;

use Cms\Auth\RateLimit\RateLimiter;
use Cms\Auth\Token\TokenType;
use Cms\Auth\Token\UserTokens;
use Cms\Contracts\Notification\Notification;
use Cms\Contracts\Notification\NotifierInterface;
use Cms\Database\Connection;
use Cms\Foundation\Paths;
use Cms\Maintenance\MaintenanceMode;
use Cms\Scheduler\Command\ScheduleListCommand;
use Cms\Scheduler\Command\ScheduleRunCommand;
use Cms\Scheduler\Job\Job;
use Cms\Scheduler\Job\JobQueue;
use Cms\Scheduler\PseudoCron;
use Cms\Scheduler\Scheduler;
use Cms\Scheduler\SchedulerLock;
use Cms\Scheduler\TaskRun;
use Cms\Scheduler\TaskStateRepository;
use Cms\Testing\Support\TestApplication;
use Cms\Testing\Support\TestServicesProvider;
use Cms\Tests\Support\AuthTestCase;
use Cms\Tests\Support\SchedulerTestLog;
use Cms\Tests\Support\SchedulerTestProvider;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class SchedulerTest extends AuthTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->app = TestApplication::create($this->appConfig, dirname($this->app->paths->storage()), [TestServicesProvider::class, SchedulerTestProvider::class]);
    }

    public function testDueTasksRunAsTheSystemActorAndTheirStateIsRecorded(): void
    {
        $results = $this->scheduler()->run(30, TaskRun::CRON, null);

        self::assertNotNull($results);
        self::assertSame('succeeded', $results['test.ok']['status']);
        self::assertSame('all good', $results['test.ok']['summary']);
        self::assertContains('ok:cron:scheduler', $this->log()->entries);
        foreach (['jobs.work', 'scheduler.housekeeping', 'auth.prune', 'notifications.prune', 'content.publish-scheduled', 'health.snapshot', 'extensions.integrity'] as $core) {
            self::assertArrayHasKey($core, $results, 'Core task ' . $core . ' ran on the first run.');
        }

        $state = $this->states()->find('test.ok');
        self::assertNotNull($state);
        self::assertSame('succeeded', $state->lastStatus);
        self::assertSame(1, $state->runCount);
        self::assertSame(0, $state->failureCount);
        self::assertSame('2026-12-07 10:00:00', $state->nextRunAt?->format('Y-m-d H:i:s'), 'An hourly task next runs at the top of the next hour.');

        $beat = $this->lock()->heartbeat();
        self::assertNotNull($beat);
        self::assertSame(TaskRun::CRON, $beat['trigger']);
        self::assertSame(TestServicesProvider::START, $beat['at']->format('Y-m-d H:i:s'));
    }

    public function testTasksRunAgainOnlyWhenDue(): void
    {
        $this->scheduler()->run(30, TaskRun::CRON, null);
        $this->log()->entries = [];

        $again = $this->scheduler()->run(30, TaskRun::CRON, null);
        self::assertNotNull($again);
        self::assertArrayNotHasKey('test.ok', $again);
        self::assertArrayNotHasKey('scheduler.housekeeping', $again);
        self::assertSame([], $this->log()->entries);

        $this->clock()->advance('+1 hour');
        $later = $this->scheduler()->run(30, TaskRun::CRON, null);
        self::assertNotNull($later);
        self::assertArrayHasKey('test.ok', $later);
        self::assertArrayHasKey('health.snapshot', $later);
        self::assertArrayNotHasKey('scheduler.housekeeping', $later, 'A daily task waits for its time.');
        self::assertSame(2, $this->states()->find('test.ok')?->runCount);
    }

    public function testAFailingTaskIsRecordedAndTheOthersStillRun(): void
    {
        $results = $this->scheduler()->run(30, TaskRun::CRON, ['test.broken', 'test.ok']);

        self::assertNotNull($results);
        self::assertSame(['test.broken', 'test.ok'], array_keys($results), 'Only the named tasks run.');
        self::assertSame('failed', $results['test.broken']['status']);
        self::assertStringContainsString('The task broke.', (string) $results['test.broken']['error']);
        self::assertSame('succeeded', $results['test.ok']['status']);
        $state = $this->states()->find('test.broken');
        self::assertNotNull($state);
        self::assertSame('failed', $state->lastStatus);
        self::assertSame(1, $state->failureCount);
        self::assertNotNull($state->nextRunAt, 'A failed task is retried at its next time, not on every run.');
    }

    public function testOnlyOneRunAtATime(): void
    {
        $other = new SchedulerLock($this->app->make(Paths::class));
        self::assertTrue($other->acquire());
        try {
            self::assertNull($this->scheduler()->run(30, TaskRun::CRON, null));
            self::assertSame([], $this->log()->entries);
        } finally {
            $other->release();
        }
        self::assertNotNull($this->scheduler()->run(30, TaskRun::CRON, null));
    }

    public function testScheduleCommands(): void
    {
        $run = new CommandTester($this->app->make(ScheduleRunCommand::class));
        self::assertSame(Command::INVALID, $run->execute(['--task' => ['no.such-task']]));
        self::assertSame(Command::INVALID, $run->execute(['--budget' => '0']));
        self::assertSame(Command::SUCCESS, $run->execute(['--task' => ['test.ok']]));
        self::assertContains('ok:manual:scheduler', $this->log()->entries);
        self::assertSame(Command::FAILURE, $run->execute(['--task' => ['test.broken']]));
        self::assertStringContainsString('test.broken: failed', $run->getDisplay());

        $list = new CommandTester($this->app->make(ScheduleListCommand::class));
        self::assertSame(Command::SUCCESS, $list->execute([]));
        $display = $list->getDisplay();
        self::assertStringContainsString('test.ok', $display);
        self::assertStringContainsString('content.publish-scheduled', $display);
        self::assertStringContainsString('Last scheduler run: 2026-12-07 09:00:00 UTC (manual)', $display);
    }

    public function testJobsRunOnceAndRecordTheirResult(): void
    {
        $queue = $this->queue();
        $job = $queue->push('test.echo', ['value' => 'hello']);
        self::assertSame(Job::QUEUED, $job->status);
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D', $job->uuid);
        self::assertTrue($queue->hasPending('test.echo'));

        $delayed = $queue->push('test.echo', ['value' => 'later'], delaySeconds: 600);
        $results = $this->scheduler()->run(30, TaskRun::CRON, ['jobs.work']);
        self::assertSame('1 done, 0 failed', $results['jobs.work']['summary'] ?? null);
        self::assertSame(['echo:hello'], $this->log()->entries);

        $done = $this->job($job->uuid);
        self::assertSame(Job::SUCCEEDED, $done->status);
        self::assertSame('echoed hello', $done->result);
        self::assertSame(1, $done->attempts);
        self::assertSame(Job::QUEUED, $this->job($delayed->uuid)->status, 'A delayed job waits.');

        $this->clock()->advance('+10 minutes');
        $this->scheduler()->run(30, TaskRun::CRON, ['jobs.work']);
        self::assertSame(['echo:hello', 'echo:later'], $this->log()->entries);
        self::assertFalse($queue->hasPending('test.echo'));
    }

    public function testFailedJobsAreRetriedWithBackoffThenFail(): void
    {
        $this->log()->failuresLeft = 10;
        $queue = $this->queue();
        $job = $queue->push('test.flaky', [], maxAttempts: 3);

        $this->scheduler()->run(30, TaskRun::CRON, ['jobs.work']);
        $retry = $this->job($job->uuid);
        self::assertSame(Job::QUEUED, $retry->status);
        self::assertSame(1, $retry->attempts);
        self::assertStringContainsString('Flaky failure 1', (string) $retry->lastError);
        self::assertSame('2026-12-07 09:01:00', $retry->availableAt->format('Y-m-d H:i:s'), 'First retry after one minute.');

        $this->scheduler()->run(30, TaskRun::CRON, ['jobs.work']);
        self::assertSame(['flaky:1'], $this->log()->entries, 'Not retried before its time.');

        $this->clock()->advance('+1 minute');
        $this->scheduler()->run(30, TaskRun::CRON, ['jobs.work']);
        self::assertSame('2026-12-07 09:03:00', $this->job($job->uuid)->availableAt->format('Y-m-d H:i:s'), 'Second retry after two more minutes.');

        $this->clock()->advance('+2 minutes');
        $this->scheduler()->run(30, TaskRun::CRON, ['jobs.work']);
        $failed = $this->job($job->uuid);
        self::assertSame(Job::FAILED, $failed->status);
        self::assertSame(3, $failed->attempts);
        self::assertNotNull($failed->finishedAt);
        self::assertSame(['flaky:1', 'flaky:2', 'flaky:3'], $this->log()->entries);
    }

    public function testAJobThatSucceedsOnRetry(): void
    {
        $this->log()->failuresLeft = 1;
        $job = $this->queue()->push('test.flaky');
        $this->scheduler()->run(30, TaskRun::CRON, ['jobs.work']);
        $this->clock()->advance('+1 minute');
        $this->scheduler()->run(30, TaskRun::CRON, ['jobs.work']);

        $done = $this->job($job->uuid);
        self::assertSame(Job::SUCCEEDED, $done->status);
        self::assertSame('finally', $done->result);
        self::assertNull($done->lastError);
    }

    public function testAbandonedAndUnknownJobs(): void
    {
        $queue = $this->queue();
        $abandoned = $queue->push('test.echo', ['value' => 'again'], maxAttempts: 2);
        self::assertNotNull($queue->reserve(), 'Reserved, then the process "dies".');
        self::assertSame(Job::RUNNING, $this->job($abandoned->uuid)->status);
        self::assertNull($queue->reserve(), 'A running job is not handed out twice.');

        $this->clock()->advance('+16 minutes');
        $unknown = $queue->push('test.nobody');
        $this->scheduler()->run(30, TaskRun::CRON, ['jobs.work']);

        $released = $this->job($abandoned->uuid);
        self::assertSame(Job::QUEUED, $released->status, 'A stale reservation is released for a retry.');
        self::assertStringContainsString('abandoned', (string) $released->lastError);
        self::assertSame(Job::QUEUED, $this->job($unknown->uuid)->status, 'Retried, like any failure.');
        self::assertStringContainsString('No handler for job type "test.nobody"', (string) $this->job($unknown->uuid)->lastError);

        $this->clock()->advance('+2 minutes');
        $this->scheduler()->run(30, TaskRun::CRON, ['jobs.work']);
        self::assertSame(Job::SUCCEEDED, $this->job($abandoned->uuid)->status);
        self::assertSame(['echo:again'], $this->log()->entries);

        $this->expectException(\InvalidArgumentException::class);
        $queue->push("Bad type\n");
    }

    public function testHousekeepingRemovesOldJobsTemporaryFilesAndLogs(): void
    {
        $queue = $this->queue();
        $old = $queue->push('test.echo', ['value' => 'old']);
        $this->scheduler()->run(30, TaskRun::CRON, ['jobs.work']);
        $this->clock()->advance('+31 days');
        $paths = $this->app->make(Paths::class);
        $now = $this->clock()->now()->getTimestamp();
        @mkdir($paths->storage('tmp/old-upload'), 0o777, true);
        file_put_contents($paths->storage('tmp/old-upload/part'), 'x');
        touch($paths->storage('tmp/old-upload'), $now - 2 * 86400);
        file_put_contents($paths->storage('tmp/fresh'), 'x');
        touch($paths->storage('tmp/fresh'), $now);
        file_put_contents($paths->logs('cms-2026-11-01.log'), 'old');
        touch($paths->logs('cms-2026-11-01.log'), $now - 40 * 86400);
        file_put_contents($paths->logs('cms-2026-12-06.log'), 'recent');
        touch($paths->logs('cms-2026-12-06.log'), $now - 86400);
        file_put_contents($paths->logs('notes.txt'), 'not a log');
        touch($paths->logs('notes.txt'), $now - 40 * 86400);

        $recent = $queue->push('test.echo', ['value' => 'recent']);
        $this->scheduler()->run(30, TaskRun::CRON, ['jobs.work']);
        $results = $this->scheduler()->run(30, TaskRun::CRON, ['scheduler.housekeeping']);

        self::assertSame('1 jobs, 1 temporary files, 1 logs removed', $results['scheduler.housekeeping']['summary'] ?? null);
        self::assertNull($queue->find($old->uuid));
        self::assertNotNull($queue->find($recent->uuid));
        self::assertDirectoryDoesNotExist($paths->storage('tmp/old-upload'));
        self::assertFileExists($paths->logs('notes.txt'), 'Only *.log files are pruned.');
        self::assertFileDoesNotExist($paths->logs('cms-2026-11-01.log'));
    }

    public function testAuthAndNotificationRetention(): void
    {
        $user = $this->createUser('member@example.com');
        $tokens = $this->app->make(UserTokens::class);
        $tokens->issue($user->id, TokenType::PasswordReset);
        $this->app->make(RateLimiter::class)->hit('login:203.0.113.9', 60);
        $notifier = $this->app->make(NotifierInterface::class);
        $notifier->notifyUser($user->uuid, new Notification('test.read', Notification::INFO, [], null));
        $notifier->notifyUser($user->uuid, new Notification('test.unread', Notification::INFO, [], null));
        $db = $this->app->make(Connection::class);
        $db->table('notifications')->where('type', 'test.read')->update(['read_at' => $this->clock()->now()]);

        $this->clock()->advance('+91 days');
        $results = $this->scheduler()->run(30, TaskRun::CRON, ['auth.prune', 'notifications.prune']);

        self::assertSame('1 rate limits, 1 tokens removed', $results['auth.prune']['summary'] ?? null);
        self::assertSame('1 notifications removed', $results['notifications.prune']['summary'] ?? null);
        self::assertSame(0, $db->table('user_tokens')->count());
        self::assertSame(['test.unread'], array_column($db->table('notifications')->select('type')->get(), 'type'), 'Unread notifications are kept.');
    }

    public function testPseudoCronRunsOnlyWhenTheSchedulerIsStale(): void
    {
        $request = new ServerRequest('GET', 'http://localhost/');
        $response = new Response(200);
        $pseudo = $this->app->make(PseudoCron::class);

        self::assertTrue($pseudo->shouldRun($request, $response), 'Never ran: run now.');
        $pseudo->run($request, $response);
        self::assertContains('ok:pseudo-cron:scheduler', $this->log()->entries);
        self::assertSame(TaskRun::PSEUDO_CRON, $this->lock()->heartbeat()['trigger'] ?? null);
        self::assertFalse($pseudo->shouldRun($request, $response), 'Just ran.');

        $this->clock()->advance('+4 minutes');
        self::assertFalse($pseudo->shouldRun($request, $response));
        $this->clock()->advance('+1 minute');
        self::assertTrue($pseudo->shouldRun($request, $response), 'Five minutes without a run.');

        $maintenance = $this->app->make(MaintenanceMode::class);
        $maintenance->activate();
        self::assertFalse($pseudo->shouldRun($request, $response), 'Not during maintenance.');
        $maintenance->deactivate();

        $config = $this->appConfig;
        $config['scheduler'] = ['pseudo_cron' => false];
        $this->app = TestApplication::create($config, dirname($this->app->paths->storage()), [TestServicesProvider::class, SchedulerTestProvider::class]);
        self::assertFalse($this->app->make(PseudoCron::class)->shouldRun($request, $response), 'Switched off in config.');
    }

    private function job(string $uuid): Job
    {
        return $this->queue()->find($uuid) ?? throw new \LogicException('No job ' . $uuid);
    }

    private function scheduler(): Scheduler
    {
        return $this->app->make(Scheduler::class);
    }

    private function queue(): JobQueue
    {
        return $this->app->make(JobQueue::class);
    }

    private function states(): TaskStateRepository
    {
        return $this->app->make(TaskStateRepository::class);
    }

    private function lock(): SchedulerLock
    {
        return $this->app->make(SchedulerLock::class);
    }

    private function log(): SchedulerTestLog
    {
        return $this->app->make(SchedulerTestLog::class);
    }
}
