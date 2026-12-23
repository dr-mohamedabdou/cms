<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Health;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Contracts\Auth\Actor;
use Cms\Database\Connection;
use Cms\Database\DatabaseConfig;
use Cms\Extension\Integrity\IntegrityTask;
use Cms\Foundation\Paths;
use Cms\Health\Command\HealthCommand;
use Cms\Health\HealthService;
use Cms\Health\HealthStatus;
use Cms\Health\WebRoot\Exposure;
use Cms\Health\WebRoot\WebRootMonitor;
use Cms\Platform\Identity\IdentityService;
use Cms\Scheduler\Scheduler;
use Cms\Scheduler\TaskRun;
use Cms\Security\ActorContext;
use Cms\Testing\Support\TestApplication;
use Cms\Testing\Support\TestServicesProvider;
use Cms\Tests\Support\AuthTestCase;
use Cms\Tests\Support\HealthTestProvider;
use Nyholm\Psr7\ServerRequest;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class HealthTest extends AuthTestCase
{
    public function testEveryCheckReportsOnAFreshSite(): void
    {
        $report = $this->health()->run();
        $statuses = [];
        foreach ($report->checks as $check) {
            $statuses[$check->name] = $check->status->value . ':' . $check->message;
        }

        self::assertSame('ok:ok', $statuses['database']);
        self::assertSame('ok:ok', $statuses['storage']);
        self::assertSame('warn:never', $statuses['scheduler']);
        self::assertSame('ok:ok', $statuses['migrations']);
        self::assertSame('ok:ok', $statuses['errors']);
        self::assertSame('ok:ok', $statuses['php']);
        self::assertSame('fail:missing', $statuses['identity'], 'The test site has no installation identity.');
        self::assertSame('ok:not_checked', $statuses['integrity']);
        self::assertSame('ok:not_checked', $statuses['webroot'], 'Only a web request can check the web root.');
        self::assertArrayHasKey('disk', $statuses);
        self::assertSame(HealthStatus::Fail, $report->status());

        $this->createIdentity();
        $this->app->make(Scheduler::class)->run(30, TaskRun::CRON, null);
        $after = $this->health()->run();
        self::assertSame(HealthStatus::Ok, $after->check('identity')?->status);
        self::assertSame('ok', $after->check('scheduler')?->message);
        self::assertSame('no_manifest', $after->check('integrity')?->message, 'The integrity task ran; a development copy has no manifest.');
    }

    public function testASchedulerThatStopsIsReported(): void
    {
        $this->app->make(Scheduler::class)->run(30, TaskRun::PSEUDO_CRON, ['test.none']);
        self::assertSame('pseudo_cron', $this->health()->run()->check('scheduler')?->message);

        $this->clock()->advance('+20 minutes');
        $report = $this->health()->run();
        $warn = $report->check('scheduler');
        self::assertNotNull($warn);
        self::assertSame(HealthStatus::Warn, $warn->status);
        self::assertSame(['minutes' => 20], $warn->parameters);

        $this->clock()->advance('+1 day');
        self::assertSame(HealthStatus::Fail, $this->health()->run()->check('scheduler')?->status);
    }

    public function testRecentErrorsInTheLogsAreCounted(): void
    {
        $logs = $this->app->make(Paths::class)->logs();
        $now = $this->clock()->now();
        $line = static fn(\DateTimeImmutable $at, string $level): string => sprintf("[%s] cms.%s: Something happened {\"x\":1} []\n", $at->format('Y-m-d\TH:i:s.uP'), $level);
        file_put_contents($logs . '/cms-2026-12-07.log', $line($now->modify('-2 hours'), 'ERROR') . $line($now->modify('-1 hour'), 'INFO') . $line($now->modify('-30 minutes'), 'CRITICAL') . "a stack trace line ERROR: not a record\n");
        file_put_contents($logs . '/cms-2026-12-05.log', $line($now->modify('-2 days'), 'ERROR'));
        touch($logs . '/cms-2026-12-07.log', $now->getTimestamp());
        touch($logs . '/cms-2026-12-05.log', $now->getTimestamp() - 2 * 86400);

        $check = $this->health()->run()->check('errors');
        self::assertNotNull($check);
        self::assertSame(HealthStatus::Warn, $check->status);
        self::assertSame(2, $check->value);

        file_put_contents($logs . '/cms-2026-12-07.log', str_repeat($line($now->modify('-5 minutes'), 'ERROR'), 120), FILE_APPEND);
        self::assertSame(HealthStatus::Fail, $this->health()->run()->check('errors')?->status);
    }

    public function testIntegrityResults(): void
    {
        $file = IntegrityTask::resultFile($this->app->make(Paths::class));
        @mkdir(dirname($file), 0o777, true);
        file_put_contents($file, json_encode(['checked_at' => '2026-12-07T03:30:00Z', 'manifest' => true, 'core_changed' => 2, 'core_added' => 0, 'extensions_changed' => []]));
        self::assertSame('fail:core_changed', $this->summary('integrity'));
        file_put_contents($file, json_encode(['checked_at' => '2026-12-07T03:30:00Z', 'manifest' => true, 'core_changed' => 0, 'core_added' => 1, 'extensions_changed' => ['plugin:x']]));
        self::assertSame('warn:changed', $this->summary('integrity'));
        file_put_contents($file, json_encode(['checked_at' => '2026-12-07T03:30:00Z', 'manifest' => true, 'core_changed' => 0, 'core_added' => 0, 'extensions_changed' => []]));
        self::assertSame('ok:ok', $this->summary('integrity'));
    }

    public function testAThrowingCheckFailsWithoutStoppingTheOthers(): void
    {
        $this->app = TestApplication::create($this->appConfig, dirname($this->app->paths->storage()), [TestServicesProvider::class, HealthTestProvider::class]);
        $report = $this->health()->run();

        self::assertSame('fail:error', $this->summary('broken'));
        self::assertSame(['error' => 'The probe fell over.'], $report->check('broken')?->parameters);
        self::assertSame(HealthStatus::Ok, $report->check('database')?->status);
    }

    public function testTheSnapshotTaskStoresTheReportAndNotifiesOnFailure(): void
    {
        $owner = $this->createUser('owner@example.test', [SystemRoles::SUPER_ADMIN]);
        $editor = $this->createUser('editor@example.test', [SystemRoles::EDITOR]);
        self::assertNull($this->health()->snapshot());

        $scheduler = $this->app->make(Scheduler::class);
        $results = $scheduler->run(30, TaskRun::CRON, ['health.snapshot']);
        self::assertSame('status fail', $results['health.snapshot']['summary'] ?? null);
        $snapshot = $this->health()->snapshot();
        self::assertNotNull($snapshot);
        self::assertSame(HealthStatus::Fail, $snapshot->status());
        self::assertSame(TestServicesProvider::START, $snapshot->checkedAt->format('Y-m-d H:i:s'));

        $db = $this->app->make(Connection::class);
        $notified = static fn(int $userId): int => $db->table('notifications')->where('user_id', $userId)->where('type', 'health.failed')->count();
        self::assertSame(1, $notified($owner->id));
        self::assertSame(0, $notified($editor->id), 'Only holders of system.health are told.');

        $this->clock()->advance('+1 hour');
        $scheduler->run(30, TaskRun::CRON, ['health.snapshot']);
        self::assertSame(1, $notified($owner->id), 'Not again while it keeps failing.');
    }

    public function testTheHealthCommand(): void
    {
        $tester = new CommandTester($this->app->make(HealthCommand::class));
        self::assertSame(Command::FAILURE, $tester->execute([]), 'Exit code 1 while a check fails.');
        self::assertStringContainsString('The installation identity is missing.', $tester->getDisplay());
        self::assertStringContainsString('Status: fail', $tester->getDisplay());

        $this->createIdentity();
        $this->app->make(Scheduler::class)->run(30, TaskRun::CRON, ['test.none']);
        self::assertSame(Command::SUCCESS, $tester->execute(['--json' => true]));
        $data = json_decode($tester->getDisplay(), true);
        self::assertIsArray($data);
        self::assertContains($data['status'], ['ok', 'warn']);
        self::assertIsArray($data['checks']);
        self::assertContains('database', array_column($data['checks'], 'name'));
    }

    /**
     * Regression for security review SR-09: the web-root check ran only in the
     * installer, so a site moved later with its whole project served was never
     * reported.
     */
    public function testTheWebRootIsCheckedAfterInstallation(): void
    {
        $paths = $this->app->make(Paths::class);
        $monitor = $this->app->make(WebRootMonitor::class);
        $request = static fn(?string $root): ServerRequest => new ServerRequest('GET', 'https://example.test/admin', [], null, '1.1', $root === null ? [] : ['DOCUMENT_ROOT' => $root]);

        self::assertSame(Exposure::Outside, $monitor->observe($request($paths->public())));
        self::assertSame('ok:ok', $this->webRootStatus());
        $checkedAt = $monitor->last()['checked_at'] ?? null;

        // The site is moved: the whole project is now the document root.
        $this->clock()->advance('+1 hour');
        self::assertSame(Exposure::Inside, $monitor->observe($request($paths->siteRoot)), 'A new document root is checked at once, without waiting a day');
        self::assertSame('fail:inside', $this->webRootStatus(), 'No server address, so no HTTP probe: inside the web root fails');
        self::assertSame(HealthStatus::Fail, $this->health()->run()->status());
        self::assertNotEquals($checkedAt, $checkedAt = $monitor->last()['checked_at'] ?? null);

        $this->clock()->advance('+1 hour');
        $monitor->observe($request($paths->siteRoot));
        self::assertEquals($checkedAt, $monitor->last()['checked_at'] ?? null, 'The same document root is not checked again within a day');
        $this->clock()->advance('+1 day');
        $monitor->observe($request($paths->siteRoot));
        self::assertNotEquals($checkedAt, $monitor->last()['checked_at'] ?? null, 'A day later it is checked again');

        self::assertSame(Exposure::Unknown, $monitor->observe($request(null), true));
        self::assertSame('warn:unknown', $this->webRootStatus());

        $tester = new CommandTester($this->app->make(HealthCommand::class));
        $tester->execute([]);
        self::assertStringContainsString('The web server did not report its document root', $tester->getDisplay(), 'The console reports the stored result');
    }

    private function webRootStatus(): string
    {
        $check = $this->health()->run()->check('webroot');
        self::assertNotNull($check);

        return $check->status->value . ':' . $check->message;
    }

    public function testTheAdminScreenNeedsItsPermission(): void
    {
        $owner = $this->createUser('owner@example.test', [SystemRoles::SUPER_ADMIN], twoFactor: true);
        $admin = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR], twoFactor: true);

        $client = $this->client();
        $this->signIn($client, $admin);
        self::assertSame(403, $client->get('/admin/system/health')->getStatusCode(), 'Administrators do not hold system.health by default.');
        $dashboard = (string) $client->get('/admin')->getBody();
        self::assertStringContainsString('Scheduled tasks are not run by cron.', $dashboard);

        $client = $this->client();
        $this->signIn($client, $owner);
        $response = $client->get('/admin/system/health');
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Site health', $html);
        self::assertStringContainsString('content.publish-scheduled', $html);
        self::assertStringContainsString('bin/cms schedule:run', $html);
        self::assertStringContainsString('The installation identity is missing.', $html);
        self::assertStringContainsString('Web root', $html, 'Viewing the screen runs the web-root check');
        self::assertNotNull($this->app->make(WebRootMonitor::class)->last());
    }

    private function summary(string $name): string
    {
        $check = $this->health()->run()->check($name);

        return $check === null ? 'missing' : $check->status->value . ':' . $check->message;
    }

    private function health(): HealthService
    {
        return $this->app->make(HealthService::class);
    }

    private function createIdentity(): void
    {
        $this->app->make(ActorContext::class)->runAs(Actor::system('test'), fn() => $this->app->make(IdentityService::class)->create('http://localhost', $this->app->make(DatabaseConfig::class)->database, 'testing', '1'));
    }
}
