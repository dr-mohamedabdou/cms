<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentStatus;
use Cms\Content\Workflow\TransitionGuards;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Validation\ValidationException;
use Cms\Extension\Api\CapabilityNotGrantedException;
use Cms\Extension\Runtime\Registration;
use Fixture\Gatekeeper\Gate;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * Transition guards (the "workflow.guard" capability, ADR-035).
 */
#[CoversNothing]
final class PluginTransitionGuardTest extends ExtensionTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->placePlugin(self::FIXTURES . '/gatekeeper');
        $this->plugins()->install('gatekeeper');
        $this->plugins()->activate('gatekeeper');
        $this->next();
        $this->app->boot();
        Gate::reset();
    }

    public function testTheGuardIsToldAboutTheTransitionAndItsItem(): void
    {
        $editor = $this->createUser('editor@example.test', ['editor']);
        $this->actAs($editor);
        $parent = $this->content()->create('page', 'en', ['title' => 'Services']);
        $child = $this->content()->create('page', 'en', ['title' => 'Permits', 'parent' => $parent->uuid]);
        $item = $this->content()->create('page', 'en', ['title' => 'Building permits', 'parent' => $child->uuid]);
        $this->service(WorkflowService::class)->apply($item->uuid, 'submit');

        self::assertSame('gatekeeper', Gate::$slug);
        $context = end(Gate::$asked);
        self::assertNotFalse($context);
        self::assertSame($item->uuid, $context->itemUuid);
        self::assertSame('page', $context->typeKey);
        self::assertSame('en', $context->language);
        self::assertSame('Building permits', $context->title);
        self::assertSame(['submit', 'draft', 'in_review'], [$context->transition, $context->from, $context->to]);
        self::assertSame([$child->uuid, $parent->uuid], $context->ancestorUuids, 'Parents, nearest first.');
        self::assertSame([$child->translationGroup, $parent->translationGroup], $context->ancestorGroups);
        self::assertSame($item->translationGroup, $context->translationGroup);
        self::assertSame($editor->uuid, $context->actorUuid);
        self::assertSame($editor->uuid, $context->ownerUuid);
        self::assertNotNull($context->revisionUuid);
        self::assertFalse($context->preview);
        self::assertFalse($context->publishes());
        self::assertSame([['transition' => 'submit', 'outcome' => 'allow', 'actor' => $editor->uuid]], Gate::$recorded);
    }

    public function testARefusalStopsTheTransitionAndHidesIt(): void
    {
        $this->actAs($this->createUser('editor@example.test', ['editor']));
        $item = $this->content()->create('post', 'en', ['title' => 'News']);
        Gate::$refuse = ['publish'];
        $workflow = $this->service(WorkflowService::class);

        self::assertArrayNotHasKey('publish', $workflow->available($item), 'A refused transition is not offered.');
        self::assertArrayHasKey('submit', $workflow->available($item));
        self::assertTrue(Gate::$asked[0]->preview);
        self::assertSame(['transition' => 'gatekeeper.refused'], $this->errors(fn() => $workflow->apply($item->uuid, 'publish')));
        self::assertSame(ContentStatus::DRAFT, $this->reload($item)->status);
        self::assertSame([], Gate::$recorded, 'Nothing is recorded for a refusal.');
        self::assertSame(0, $this->db->table('workflow_events')->count());
    }

    public function testAHoldKeepsTheStateAndIsRecordedInTheHistory(): void
    {
        $contributor = $this->createUser('contributor@example.test', ['contributor']);
        $editor = $this->createUser('editor@example.test', ['editor']);
        $workflow = $this->service(WorkflowService::class);
        Gate::$steps = 2;
        $this->actAs($contributor);
        $item = $this->content()->create('post', 'en', ['title' => 'Budget']);
        $workflow->apply($item->uuid, 'submit');

        $this->actAs($editor);
        $result = $workflow->step($item->uuid, 'approve', 'Looks right.');
        self::assertNotNull($result->held);
        self::assertSame('gatekeeper.held', $result->held->messageKey);
        self::assertSame(['step' => 1, 'steps' => 2], $result->held->parameters);
        self::assertSame(ContentStatus::IN_REVIEW, $result->item->status);
        self::assertSame(ContentStatus::IN_REVIEW, $this->reload($item)->status);
        self::assertNull($this->reload($item)->publishedRevisionId);

        $history = $workflow->history($item);
        self::assertSame('approve', $history[0]['transition']);
        self::assertSame(['in_review', 'in_review'], [$history[0]['from'], $history[0]['to']]);
        self::assertSame('Looks right.', $history[0]['comment']);
        self::assertSame(['key' => 'gatekeeper.held', 'parameters' => ['step' => 1, 'steps' => 2]], $history[0]['held']);
        self::assertNull($history[1]['held']);
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'content.transition_held')->count());
        self::assertSame(0, $this->db->table('notifications')->where('user_id', $contributor->id)->count(), 'The owner hears only of the outcome.');

        $published = $workflow->step($item->uuid, 'approve');
        self::assertNull($published->held);
        self::assertSame(ContentStatus::PUBLISHED, $published->item->status);
        self::assertSame(['allow', 'hold', 'allow'], array_column(Gate::$recorded, 'outcome'));
    }

    public function testAFailingGuardRefusesAndAFailingRecordRollsBack(): void
    {
        $this->actAs($this->createUser('editor@example.test', ['editor']));
        $item = $this->content()->create('post', 'en', ['title' => 'News']);
        $workflow = $this->service(WorkflowService::class);

        Gate::$failing = true;
        self::assertSame([], $workflow->available($item), 'Nothing is offered while the guard fails.');
        self::assertSame(['transition' => TransitionGuards::FAILED], $this->errors(fn() => $workflow->apply($item->uuid, 'publish')));
        self::assertSame(ContentStatus::DRAFT, $this->reload($item)->status);

        Gate::$failing = false;
        Gate::$failingRecord = true;
        try {
            $workflow->apply($item->uuid, 'publish');
            self::fail('A failing record() was ignored.');
        } catch (\RuntimeException $e) {
            self::assertSame('The gate cannot write.', $e->getMessage());
        }
        self::assertSame(ContentStatus::DRAFT, $this->reload($item)->status, 'The change was rolled back.');
        self::assertSame(0, $this->db->table('workflow_events')->count());
    }

    public function testScheduledPublishingIsNotGuarded(): void
    {
        $this->actAs($this->createUser('editor@example.test', ['editor']));
        $clock = $this->clock();
        $item = $this->content()->create('post', 'en', ['title' => 'Later', 'publish_at' => $clock->now()->modify('+1 hour')->format('Y-m-d\TH:i')], new \DateTimeZone('UTC'));
        $item = $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
        self::assertSame(ContentStatus::SCHEDULED, $item->status);
        Gate::$refuse = ['publish', 'scheduled_publish'];
        $clock->advance('+2 hours');
        $this->actAs(null);
        self::assertSame(['published' => 1, 'unpublished' => 0], $this->service(WorkflowService::class)->runSchedule());
    }

    public function testADeactivatedGuardIsNoLongerAsked(): void
    {
        Gate::$refuse = ['publish'];
        $this->plugins()->deactivate('gatekeeper');
        $this->next();
        $this->app->boot();
        $this->actAs($this->createUser('editor@example.test', ['editor']));
        $item = $this->content()->create('post', 'en', ['title' => 'Free']);
        self::assertSame(ContentStatus::PUBLISHED, $this->service(WorkflowService::class)->apply($item->uuid, 'publish')->status);
        self::assertSame([], Gate::$asked);
    }

    public function testTheCapabilityIsRequiredAndOnlyOwnClassesAreAccepted(): void
    {
        try {
            (new Registration('gatekeeper', []))->transitionGuard(Gate::class);
            self::fail('A guard was registered without the capability.');
        } catch (CapabilityNotGrantedException) {
        }
        $this->expectException(\InvalidArgumentException::class);
        $foreign = new class implements \Cms\Contracts\Workflow\TransitionGuardInterface {
            public function decide(\Cms\Contracts\Workflow\TransitionContext $context): \Cms\Contracts\Workflow\TransitionDecision
            {
                return \Cms\Contracts\Workflow\TransitionDecision::allow();
            }

            public function record(\Cms\Contracts\Workflow\TransitionContext $context, \Cms\Contracts\Workflow\TransitionDecision $outcome): void {}
        };
        (new Registration('gatekeeper', ['workflow.guard']))->transitionGuard($foreign::class);
    }

    /**
     * @return array<string, string>
     */
    private function errors(callable $action): array
    {
        try {
            $action();
        } catch (ValidationException $e) {
            return $e->errors;
        }
        self::fail('No validation error.');
    }

    private function reload(ContentItem $item): ContentItem
    {
        $found = $this->service(\Cms\Content\Item\ContentItemRepository::class)->findByUuid($item->uuid, true);
        self::assertNotNull($found);

        return $found;
    }
}
