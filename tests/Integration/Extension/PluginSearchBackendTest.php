<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Search\SearchBackendInterface;
use Cms\Extension\Api\CapabilityNotGrantedException;
use Cms\Extension\Runtime\Registration;
use Cms\Scheduler\Job\JobQueue;
use Cms\Scheduler\Job\JobWorker;
use Cms\Search\BackendRegistry;
use Cms\Search\Rebuilder;
use Cms\Search\SearchService;
use Cms\Search\SearchState;
use Cms\Tests\Integration\Search\SearchBackendContract;
use Fixture\Lookup\LookupBackend;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * A plugin's search backend (the "search.backend" capability, ADR-034).
 */
#[CoversNothing]
final class PluginSearchBackendTest extends ExtensionTestCase
{
    use SearchBackendContract;

    protected function setUp(): void
    {
        parent::setUp();
        $this->placePlugin(self::FIXTURES . '/lookup');
        $this->plugins()->install('lookup');
        $this->plugins()->activate('lookup');
        $this->next();
        $this->app->boot();
        LookupBackend::$documents = [];
        LookupBackend::$failing = false;
    }

    protected function contractBackend(): SearchBackendInterface
    {
        $backend = $this->service(BackendRegistry::class)->all()['lookup'] ?? null;
        self::assertNotNull($backend);

        return $backend;
    }

    public function testThePluginEngineAnswersOnceFilledAndTheIndexStepsInWhenItFails(): void
    {
        $this->publish('Annual budget report');
        self::assertSame('lookup', $this->contractBackend()->key());
        self::assertSame('lookup', LookupBackend::$slug, 'The backend got its plugin context.');
        self::assertSame([], LookupBackend::$documents, 'Nothing is sent before it is chosen.');

        self::assertTrue($this->service(Rebuilder::class)->choose('lookup'));
        self::assertFalse($this->service(Rebuilder::class)->choose('lookup'));
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'search.backend_chosen')->count());
        self::assertSame('database', $this->service(SearchService::class)->search('budget', 'en', [], 10, 0)->engine, 'The index answers while the engine is filled.');
        $this->runJobs();
        self::assertSame(SearchState::READY, $this->service(SearchState::class)->get()['status']);
        self::assertCount(1, LookupBackend::$documents);

        $results = $this->service(SearchService::class)->search('budget', 'en', [], 10, 0);
        self::assertSame('lookup', $results->engine);
        self::assertSame(['Annual budget report'], array_map(static fn($item): string => $item->title, $results->items()));

        $item = $this->publish('Budget hearing');
        $this->runJobs();
        self::assertArrayHasKey($item->uuid, LookupBackend::$documents, 'Changes reach the engine through the job queue.');
        $this->service(WorkflowService::class)->apply($item->uuid, 'unpublish');
        $this->runJobs();
        self::assertSame(1, $this->service(SearchService::class)->search('budget', 'en', [], 10, 0)->total);

        LookupBackend::$failing = true;
        $results = $this->service(SearchService::class)->search('budget', 'en', [], 10, 0);
        self::assertSame('database', $results->engine, 'A failing engine falls back to the index.');
        self::assertSame(1, $results->total);
    }

    public function testAnUnknownBackendIsRefusedAndAMissingOneFallsBack(): void
    {
        try {
            $this->service(Rebuilder::class)->choose('nowhere');
            self::fail('An unknown backend was accepted.');
        } catch (\Cms\Contracts\Validation\ValidationException $e) {
            self::assertSame(['backend' => 'validation.invalid'], $e->errors);
        }
        $this->service(Rebuilder::class)->choose('lookup');
        $this->runJobs();
        $this->plugins()->deactivate('lookup');
        $this->next();
        $this->app->boot();

        self::assertSame('database', $this->service(BackendRegistry::class)->selected()->key(), 'A deactivated engine stops answering.');
    }

    public function testTheCapabilityIsRequired(): void
    {
        $without = new Registration('lookup', []);
        $this->expectException(CapabilityNotGrantedException::class);
        $without->searchBackend(LookupBackend::class);
    }

    public function testOnlyTheOwnPluginsBackendsAreAccepted(): void
    {
        $with = new Registration('lookup', ['search.backend']);
        $this->expectException(\InvalidArgumentException::class);
        $with->searchBackend(\Cms\Search\DatabaseBackend::class);
    }

    private function publish(string $title): \Cms\Content\Item\ContentItem
    {
        return $this->service(WorkflowService::class)->apply($this->content()->create('post', 'en', ['title' => $title])->uuid, 'publish');
    }

    private function runJobs(): void
    {
        $queue = $this->service(JobQueue::class);
        $worker = $this->service(JobWorker::class);
        for ($i = 0; $i < 50 && ($job = $queue->reserve()) !== null; $i++) {
            $worker->runJob($job);
        }
    }
}
