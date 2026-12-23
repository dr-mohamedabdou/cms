<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Content;

use Cms\Content\Item\ContentItem;
use Cms\Content\Workflow\WorkflowService;
use Cms\Extension\Runtime\Services\ContentAccessService;
use Cms\Theme\PublicContent;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * ADR-039: the public tree of a hierarchical type, and text search in the
 * plugin query, for the directory module's departments and people.
 */
#[CoversClass(PublicContent::class)]
#[CoversClass(ContentAccessService::class)]
final class PublicTreeTest extends ContentTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->actAs($this->createUser('editor@example.test', ['editor']));
    }

    public function testATreeHoldsLiveRestrictedFreeItemsInOrder(): void
    {
        $board = $this->live('Board', ['menu_order' => 1]);
        $finance = $this->live('Finance', ['parent' => $board->uuid, 'menu_order' => 2]);
        $payroll = $this->live('Payroll', ['parent' => $finance->uuid]);
        $audit = $this->live('Audit', ['parent' => $finance->uuid]);
        $this->live('Legal', ['parent' => $board->uuid, 'menu_order' => 1]);
        $draft = $this->page('Draft unit', 'en', ['parent' => $board->uuid]);
        $this->live('Under a draft', ['parent' => $draft->uuid]);
        $this->live('Members only', ['parent' => $board->uuid, 'visibility' => 'roles', 'visibility_roles' => ['author']]);
        $this->live('Library', ['menu_order' => 2]);
        $this->content()->translate($board->uuid, 'ar');

        $access = new ContentAccessService('tester', true, false, $this->app);
        $tree = $access->tree('page', 'en');
        self::assertSame(
            [['Board', 0, null], ['Legal', 1, $board->uuid], ['Finance', 1, $board->uuid], ['Audit', 2, $finance->uuid], ['Payroll', 2, $finance->uuid], ['Library', 0, null]],
            array_map(static fn(array $item): array => [$item['title'], $item['depth'], $item['parent']], $tree),
            'Menu order, then title; drafts, what lies under them and restricted items are left out.',
        );
        self::assertSame($payroll->uuid, $tree[4]['uuid']);
        self::assertArrayHasKey('fields', $tree[0], 'Items come in the representation of find().');

        self::assertSame(['Finance', 'Audit', 'Payroll'], array_column($access->tree('page', 'en', $finance->uuid), 'title'));
        self::assertSame([0, 1, 1], array_column($access->tree('page', 'en', $finance->uuid), 'depth'));
        self::assertSame(['Board', 'Library'], array_column($access->tree('page', 'en', null, 0), 'title'), 'Depth 0 is the top level only.');
        self::assertSame([], $access->tree('page', 'en', $draft->uuid), 'A hidden root gives nothing.');
        self::assertSame([], $access->tree('page', 'ar', $board->uuid), 'A root in another language gives nothing.');
        self::assertSame([], $access->tree('page', 'en', '01890000-0000-7000-8000-000000000000'));
        self::assertSame([], $access->tree('post', 'en'), 'Posts are not hierarchical.');
        self::assertCount(1, $access->tree('page', 'en', $audit->uuid));
    }

    public function testAQueryCanSearchTitlesAndSummaries(): void
    {
        $this->live('Nadia Haddad', ['excerpt' => 'Head of payroll']);
        $this->live('Omar Saleh', ['excerpt' => 'Auditor']);
        $this->live('Rami 100% Khalil', ['excerpt' => 'Clerk']);
        $access = new ContentAccessService('tester', true, false, $this->app);

        self::assertSame(['Nadia Haddad'], array_column($access->query('page', 'en', [], 'title', 10, 0, 'nadia')['items'], 'title'));
        self::assertSame(['Nadia Haddad'], array_column($access->query('page', 'en', [], 'title', 10, 0, 'PAYROLL')['items'], 'title'), 'The summary counts too.');
        self::assertSame(['Rami 100% Khalil'], array_column($access->query('page', 'en', [], 'title', 10, 0, '100%')['items'], 'title'), 'LIKE wildcards are literal.');
        self::assertSame(3, $access->query('page', 'en', [], 'title', 10, 0, '   ')['total'], 'Blank search lists everything.');
        self::assertSame(['Rami 100% Khalil'], array_column($access->query('page', 'en', [], 'title', 10, 0, '%')['items'], 'title'), 'A lone % matches only a literal %.');
    }

    /**
     * @param array<string, mixed> $input
     */
    private function live(string $title, array $input = []): ContentItem
    {
        $item = $this->page($title, 'en', $input);

        return $this->service(WorkflowService::class)->apply($item->uuid, 'publish');
    }
}
