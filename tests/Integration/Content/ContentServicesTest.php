<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Content;

use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentReader;
use Cms\Content\Item\ContentStatus;
use Cms\Content\Item\RevisionRepository;
use Cms\Content\Item\TrashService;
use Cms\Content\Json;
use Cms\Content\Schema\ContentTypeService;
use Cms\Content\Schema\FieldGroupService;
use Cms\Content\Taxonomy\TermService;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Foundation\Uid\IdGenerator;

final class ContentServicesTest extends ContentTestCase
{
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

    public function testCreatesDraftsWithSlugsAndRevisions(): void
    {
        $this->actAs($this->createUser('editor@example.test', ['editor']));
        $page = $this->page('About Us', 'en', ['blocks' => [['type' => 'paragraph', 'attrs' => ['text' => 'Hello **world**']]]]);
        self::assertSame('about-us', $page->slug);
        self::assertSame(ContentStatus::DRAFT, $page->status);
        self::assertSame(1, $page->revisionCount);
        self::assertSame('about-us-2', $this->page('About us!')->slug);
        self::assertSame('من-نحن', $this->page('من نحن', 'ar')->slug);
        self::assertSame(['slug' => 'validation.content.slug_taken'], $this->errors(fn() => $this->page('Other', 'en', ['slug' => 'about-us'])));
        self::assertSame(['slug' => 'validation.content.slug'], $this->errors(fn() => $this->page('Other', 'en', ['slug' => 'Bad Slug'])));
        self::assertSame(['blocks.0.attrs.text' => 'validation.required'], $this->errors(fn() => $this->page('X', 'en', ['blocks' => [['type' => 'paragraph']]])));

        $revision = $this->content()->currentRevision($page);
        self::assertNotNull($revision);
        // MySQL's JSON type reorders object keys; compare without key order.
        self::assertSame(Json::canonical([['type' => 'paragraph', 'v' => 1, 'attrs' => ['text' => 'Hello **world**']]]), Json::canonical($revision->blocks));
    }

    public function testSavesUseOptimisticLocking(): void
    {
        $this->actAs($this->createUser('editor@example.test', ['editor']));
        $page = $this->page('Draft');
        $saved = $this->content()->save($page->uuid, ['revision' => 1, 'title' => 'Draft 2']);
        self::assertSame(2, $saved->revisionCount);
        self::assertSame('Draft 2', $saved->title);
        self::assertSame('draft', $saved->slug, 'The slug does not follow later title changes.');
        self::assertSame(2, $this->content()->save($page->uuid, ['revision' => 2, 'title' => 'Draft 2', 'menu_order' => '5'])->revisionCount, 'A save without content changes writes no revision.');
        self::assertSame(['revision' => 'validation.content.conflict'], $this->errors(fn() => $this->content()->save($page->uuid, ['revision' => 1, 'title' => 'Stale'])));

        $first = $this->service(RevisionRepository::class)->forItem($page->id, 10)[1];
        $restored = $this->content()->restoreRevision($page->uuid, $first->uuid);
        self::assertSame(3, $restored->revisionCount);
        self::assertSame('Draft', $restored->title);
    }

    public function testOwnershipRules(): void
    {
        $contributor = $this->createUser('contributor@example.test', ['contributor']);
        $other = $this->createUser('other@example.test', ['contributor']);
        $this->actAs($contributor);
        $page = $this->page('Mine');

        $this->actAs($other);
        try {
            $this->content()->save($page->uuid, ['revision' => 1, 'title' => 'Theirs']);
            self::fail('A contributor edited another contributor\'s page.');
        } catch (AuthorizationException) {
        }
        $this->actAs($this->createUser('viewer@example.test', ['viewer']));
        $this->expectException(AuthorizationException::class);
        $this->page('Viewer page');
    }

    public function testEditorialWorkflow(): void
    {
        $contributor = $this->createUser('contributor@example.test', ['contributor']);
        $editor = $this->createUser('editor@example.test', ['editor']);
        $workflow = $this->service(WorkflowService::class);

        $this->actAs($contributor);
        $post = $this->content()->create('post', 'en', ['title' => 'News']);
        self::assertSame(['submit'], array_keys($workflow->available($post)));
        try {
            $workflow->apply($post->uuid, 'publish');
            self::fail('A contributor published.');
        } catch (AuthorizationException) {
        }
        $post = $workflow->apply($post->uuid, 'submit');
        self::assertSame(ContentStatus::IN_REVIEW, $post->status);

        $this->actAs($editor);
        self::assertSame(['comment' => 'validation.content.comment_required'], $this->errors(fn() => $workflow->apply($post->uuid, 'reject')));
        $post = $workflow->apply($post->uuid, 'reject', 'Please add sources.');
        self::assertSame(ContentStatus::DRAFT, $post->status);
        $notifications = $this->service(Connection::class)->table('notifications')->where('user_id', $contributor->id)->get();
        self::assertCount(1, $notifications);
        self::assertSame('content.rejected', $notifications[0]['type']);

        $this->actAs($contributor);
        $workflow->apply($post->uuid, 'submit');
        $this->actAs($editor);
        $post = $workflow->apply($post->uuid, 'approve');
        self::assertSame(ContentStatus::PUBLISHED, $post->status);
        self::assertSame($post->currentRevisionId, $post->publishedRevisionId);
        self::assertNotNull($post->publishedAt);
        self::assertSame(['approve', 'submit', 'reject', 'submit'], array_column($workflow->history($post), 'transition'));

        // A contributor's later edit is a pending change; the live revision stays until it is published.
        $this->actAs($contributor);
        $edited = $this->content()->save($post->uuid, ['revision' => $post->revisionCount, 'title' => 'News (updated)']);
        self::assertTrue($edited->hasPendingChanges());
        self::assertSame([], array_keys($workflow->available($edited)));
        $this->actAs($editor);
        $republished = $workflow->apply($post->uuid, 'publish');
        self::assertFalse($republished->hasPendingChanges());
        self::assertEquals($post->publishedAt, $republished->publishedAt, 'Republishing keeps the first publication date.');
    }

    public function testAuthorsPublishOwnButNotOthers(): void
    {
        $author = $this->createUser('author@example.test', ['author']);
        $contributor = $this->createUser('contributor@example.test', ['contributor']);
        $workflow = $this->service(WorkflowService::class);
        $this->actAs($contributor);
        $theirs = $this->content()->create('post', 'en', ['title' => 'Theirs']);
        $this->actAs($author);
        $mine = $this->content()->create('post', 'en', ['title' => 'Mine']);
        self::assertSame(ContentStatus::PUBLISHED, $workflow->apply($mine->uuid, 'publish')->status);
        $this->expectException(AuthorizationException::class);
        $workflow->apply($theirs->uuid, 'publish');
    }

    public function testScheduling(): void
    {
        $this->clock()->set('2026-12-06 10:00:00');
        $this->actAs($this->createUser('editor@example.test', ['editor']));
        $workflow = $this->service(WorkflowService::class);
        $riyadh = new \DateTimeZone('Asia/Riyadh');
        $page = $this->content()->create('page', 'en', ['title' => 'Launch', 'publish_at' => '2026-12-06T14:00', 'unpublish_at' => '2026-12-08T12:00'], $riyadh);
        self::assertSame('2026-12-06 11:00', $page->publishAt?->format('Y-m-d H:i'), 'Local time (UTC+3) is stored in UTC.');
        $page = $workflow->apply($page->uuid, 'publish');
        self::assertSame(ContentStatus::SCHEDULED, $page->status);
        self::assertFalse($page->isLive($this->clock()->now()));

        $this->clock()->set('2026-12-06 11:30:00');
        self::assertTrue($page->isLive($this->clock()->now()), 'Scheduled items are live once their time has passed, before the scheduler runs.');
        self::assertSame(['published' => 1, 'unpublished' => 0], $workflow->runSchedule());
        $page = $this->content()->require($page->uuid);
        self::assertSame(ContentStatus::PUBLISHED, $page->status);
        self::assertSame('2026-12-06 11:00', $page->publishedAt?->format('Y-m-d H:i'));

        $this->clock()->set('2026-12-08 09:00:00');
        self::assertSame(['published' => 0, 'unpublished' => 1], $workflow->runSchedule());
        self::assertSame(ContentStatus::DRAFT, $this->content()->require($page->uuid)->status);
        self::assertSame(['unpublish_at' => 'validation.content.unpublish_order'], $this->errors(fn() => $this->page('Bad', 'en', ['publish_at' => '2026-12-09T10:00', 'unpublish_at' => '2026-12-09T09:00'])));
    }

    public function testTrashRestoreAndPurge(): void
    {
        $this->actAs($this->createUser('editor@example.test', ['editor']));
        $trash = $this->service(TrashService::class);
        $parent = $this->page('Parent');
        $child = $this->page('Child', 'en', ['parent' => $parent->uuid]);
        self::assertSame($parent->uuid, $child->parentUuid);
        $this->service(WorkflowService::class)->apply($parent->uuid, 'publish');

        $trashed = $trash->trash($parent->uuid);
        self::assertSame(ContentStatus::TRASH, $trashed->status);
        self::assertSame(ContentStatus::PUBLISHED, $trashed->trashedStatus);
        self::assertSame(['item' => 'validation.content.trashed'], $this->errors(fn() => $this->content()->save($parent->uuid, ['revision' => 1, 'title' => 'X'])));
        self::assertSame(ContentStatus::PUBLISHED, $trash->restore($parent->uuid)->status);

        try {
            $trash->purge($parent->uuid);
            self::fail('An editor purged content.');
        } catch (AuthorizationException) {
        }
        $this->actAs($this->createUser('admin@example.test', ['administrator']));
        self::assertSame(['item' => 'validation.content.not_trashed'], $this->errors(fn() => $trash->purge($parent->uuid)));
        $trash->trash($parent->uuid);
        self::assertSame(['item' => 'validation.content.has_children'], $this->errors(fn() => $trash->purge($parent->uuid)));
        $trash->trash($child->uuid);
        $trash->purge($child->uuid);
        $trash->purge($parent->uuid);
        self::assertNull($this->service(ContentItemRepository::class)->findByUuid($parent->uuid));
        self::assertSame(0, $this->service(Connection::class)->table('content_revisions')->count());
    }

    public function testHierarchyRejectsCycles(): void
    {
        $this->actAs(null);
        $a = $this->page('A');
        $b = $this->page('B', 'en', ['parent' => $a->uuid]);
        self::assertSame(['parent' => 'validation.content.parent'], $this->errors(fn() => $this->content()->save($a->uuid, ['revision' => 1, 'parent' => $b->uuid])));
        self::assertSame(['parent' => 'validation.content.parent'], $this->errors(fn() => $this->page('C', 'ar', ['parent' => $a->uuid])));
        // The same slug may be used under different parents.
        self::assertSame('b', $this->page('B')->slug);
    }

    public function testTranslationsAndSharedFields(): void
    {
        $this->actAs(null);
        $this->service(FieldGroupService::class)->create([
            'key' => 'event_details',
            'name' => ['en' => 'Event details'],
            'types' => ['page'],
            'fields' => [
                ['key' => 'starts', 'type' => 'date', 'label' => ['en' => 'Starts'], 'translatable' => '0', 'indexed' => '1'],
                ['key' => 'venue', 'type' => 'text', 'label' => ['en' => 'Venue']],
            ],
        ]);
        $en = $this->page('Conference', 'en', ['fields' => ['starts' => '2027-03-01', 'venue' => 'Hall A']]);
        $ar = $this->content()->translate($en->uuid, 'ar');
        self::assertSame($en->translationGroup, $ar->translationGroup);
        self::assertSame('ar', $ar->language);
        self::assertSame(['language' => 'validation.content.translation_exists'], $this->errors(fn() => $this->content()->translate($en->uuid, 'ar')));

        $this->content()->save($en->uuid, ['revision' => 1, 'fields' => ['starts' => '2027-04-01', 'venue' => 'Hall B']]);
        $arRevision = $this->content()->currentRevision($this->content()->require($ar->uuid));
        self::assertSame(Json::canonical(['starts' => '2027-04-01', 'venue' => 'Hall A']), Json::canonical($arRevision?->fields), 'Only non-translatable fields sync.');

        $switcher = $this->service(ContentReader::class)->switcher($en);
        self::assertSame(['ar', 'en'], array_column($switcher, 'language'));
        self::assertSame([false, false], array_column($switcher, 'live'));

        $index = $this->service(Connection::class)->table('content_field_index')->where('content_item_id', $en->id)->get();
        self::assertCount(1, $index);
        self::assertSame('starts', $index[0]['field_key']);
        self::assertStringStartsWith('2027-04-01 00:00:00', \Cms\Database\Row::string($index[0], 'value_datetime'));
    }

    public function testTermsAndRelations(): void
    {
        $this->actAs($this->createUser('editor@example.test', ['editor']));
        $terms = $this->service(TermService::class);
        $news = $terms->create('category', 'en', ['name' => 'News']);
        $local = $terms->create('category', 'en', ['name' => 'Local', 'parent' => $news->uuid]);
        $arabic = $terms->create('category', 'ar', ['name' => 'أخبار'], $news->uuid);
        self::assertSame($news->translationGroup, $arabic->translationGroup);
        self::assertSame(['parent' => 'validation.content.parent'], $this->errors(fn() => $terms->update($news->uuid, ['name' => 'News', 'parent' => $local->uuid])));
        self::assertSame(['parent' => 'validation.content.parent'], $this->errors(fn() => $terms->create('tag', 'en', ['name' => 'x', 'parent' => $news->uuid])));

        $post = $this->content()->create('post', 'en', ['title' => 'Post', 'terms' => ['category' => [$local->uuid]]]);
        self::assertSame(['category' => [$local->uuid]], $this->service(\Cms\Content\Taxonomy\TaxonomyRepository::class)->termUuidsFor($post->id));
        self::assertSame(['terms.category' => 'validation.content.term'], $this->errors(fn() => $this->content()->create('post', 'en', ['title' => 'P2', 'terms' => ['category' => [$arabic->uuid]]])));

        $shared = $this->content()->create('reusable_block', 'en', ['title' => 'Footer note', 'blocks' => [['type' => 'paragraph', 'attrs' => ['text' => 'Shared']]]]);
        $page = $this->page('Uses block', 'en', ['blocks' => [['type' => 'reusable_block', 'attrs' => ['ref' => $shared->uuid]]]]);
        $relations = $this->service(Connection::class)->table('content_relations')->where('from_item_id', $page->id)->get();
        self::assertCount(1, $relations);
        self::assertSame($shared->uuid, IdGenerator::bytesToUuid(\Cms\Database\Row::string($relations[0], 'to_item_uuid')));
        self::assertSame(['blocks.0.attrs.ref' => 'validation.content.relation'], $this->errors(fn() => $this->page('Bad ref', 'en', ['blocks' => [['type' => 'reusable_block', 'attrs' => ['ref' => $page->uuid]]]])));

        $terms->delete($news->uuid);
        self::assertNull($terms->require($local->uuid)->parentUuid, 'Children of a deleted term move up.');
    }

    public function testVisibility(): void
    {
        $editor = $this->createUser('editor@example.test', ['editor']);
        $this->actAs($editor);
        $page = $this->page('Members', 'en', ['visibility' => 'roles', 'visibility_roles' => ['author']]);
        $reader = $this->service(ContentReader::class);
        self::assertSame(['author'], $reader->visibilityRoles($page));
        $author = $this->createUser('author@example.test', ['author']);
        self::assertTrue($reader->isVisible($page, $author->id, false, false));
        self::assertFalse($reader->isVisible($page, $editor->id, false, false));
        self::assertFalse($reader->isVisible($page, null, false, false));

        $secret = $this->page('Secret', 'en', ['visibility' => 'password', 'password' => 'open sesame']);
        self::assertTrue($reader->checkPassword($secret, 'open sesame'));
        self::assertFalse($reader->checkPassword($secret, 'wrong'));
        self::assertSame(['password' => 'validation.content.visibility_password'], $this->errors(fn() => $this->page('No password', 'en', ['visibility' => 'password'])));
    }

    public function testAdminDefinedTypesRegisterPermissions(): void
    {
        $this->actAs($this->createUser('admin@example.test', ['administrator']));
        $types = $this->service(ContentTypeService::class);
        $type = $types->create(['key' => 'event', 'name' => ['en' => 'Event', 'ar' => 'فعالية'], 'name_plural' => ['en' => 'Events', 'ar' => 'الفعاليات'], 'supports' => ['excerpt', 'blocks'], 'workflow' => 'direct', 'routable' => '1']);
        self::assertSame(['title', 'excerpt', 'blocks'], $type->supports);
        $db = $this->service(Connection::class);
        self::assertSame(6, $db->table('permissions')->where('source', 'content_type:event')->count());

        $this->actAs($this->createUser('contributor@example.test', ['contributor']));
        $event = $this->content()->create('event', 'en', ['title' => 'Open day']);
        self::assertSame('event', $event->typeKey);

        $this->actAs($this->createUser('admin2@example.test', ['administrator']));
        self::assertSame(['key' => 'validation.content.type_has_items'], $this->errors(fn() => $types->delete('event')));
        self::assertSame(['key' => 'validation.content.system_type'], $this->errors(fn() => $types->delete('page')));
        self::assertSame(['key' => 'validation.content.key'], $this->errors(fn() => $types->create(['key' => 'view', 'name' => ['en' => 'V'], 'name_plural' => ['en' => 'V'], 'workflow' => 'direct'])));
        $this->service(TrashService::class)->trash($event->uuid);
        $this->service(TrashService::class)->purge($event->uuid);
        $types->delete('event');
        self::assertSame(0, $db->table('permissions')->where('source', 'content_type:event')->count());
    }

    public function testFieldGroupDefinitionsAreValidated(): void
    {
        $this->actAs(null);
        $groups = $this->service(FieldGroupService::class);
        $errors = $this->errors(fn() => $groups->create([
            'key' => 'bad',
            'name' => ['en' => 'Bad'],
            'types' => ['page', 'nope'],
            'fields' => [
                ['key' => 'a', 'type' => 'text', 'label' => ['en' => 'A']],
                ['key' => 'a', 'type' => 'select', 'label' => ['en' => 'A2'], 'config' => '{"options": []}'],
                ['key' => 'c', 'type' => 'vendor/none', 'label' => ['en' => 'C']],
                ['key' => 'd', 'type' => 'repeater', 'label' => ['en' => 'D'], 'config' => ['fields' => [['key' => 'x', 'type' => 'text']]]],
            ],
        ]));
        ksort($errors);
        self::assertSame([
            'fields.1.config' => 'validation.content.options',
            'fields.1.key' => 'validation.content.key_taken',
            'fields.2.type' => 'validation.content.unknown_type',
            'fields.3.config.fields.0.label' => 'validation.required',
            'types' => 'validation.content.type',
        ], $errors);
    }
}
