<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Content;

use Cms\Admin\Content\EditorOperation;
use Cms\Admin\Content\EditorView;
use Cms\Admin\Http\Content\ContentController;
use Cms\Admin\Http\Content\FieldGroupController;
use Cms\Admin\Http\Content\TermController;
use Cms\Auth\AuthenticationService;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Auth\User\User;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentStatus;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Tests\Support\TestClient;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ResponseInterface;

/**
 * The content administration over HTTP (ADR-025): pages and posts are
 * created, edited with blocks and fields, moved through the workflow,
 * translated, restored and trashed in both languages, with no JavaScript.
 */
#[CoversClass(ContentController::class)]
#[CoversClass(EditorOperation::class)]
#[CoversClass(EditorView::class)]
#[CoversClass(FieldGroupController::class)]
#[CoversClass(TermController::class)]
final class ContentAdminTest extends ContentTestCase
{
    public function testAnEditorCreatesEditsPublishesAndTranslatesAPage(): void
    {
        [$client] = $this->signedIn(SystemRoles::EDITOR);

        $html = $this->ok($client->get('/admin/content/page/new?language=en'));
        self::assertStringContainsString('<h1 class="h3 mb-4">New Page</h1>', $html);

        // Add a heading block without saving: the form comes back with it and focus moves to it.
        $response = $client->post('/admin/content/page', ['language' => 'en', 'title' => 'About us', 'op' => 'add:root', 'add_type' => ['root' => 'heading']]);
        $html = $this->ok($response);
        self::assertStringContainsString('data-focus="block-0"', $html);
        self::assertStringContainsString('name="blocks[0][attrs][text]"', $html);
        self::assertStringContainsString('<option value="2" selected>', $html, 'A new heading starts at level 2');
        self::assertStringContainsString('value="About us"', $html);
        self::assertSame(0, $this->db->table('content_items')->count());

        // Saving with an invalid block reports the error against the block field.
        $response = $client->post('/admin/content/page', ['language' => 'en', 'title' => 'About us', 'op' => 'save', 'blocks' => [['type' => 'heading', 'attrs' => ['level' => '2', 'text' => '']]]]);
        self::assertSame(422, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('href="#f-blocks-0-attrs-text"', $html);
        self::assertStringContainsString('id="f-blocks-0-attrs-text"', $html);

        $response = $client->post('/admin/content/page', [
            'language' => 'en', 'title' => 'About us', 'op' => 'save',
            'blocks' => [
                ['type' => 'heading', 'attrs' => ['level' => '2', 'text' => 'Who we are']],
                ['type' => 'paragraph', 'attrs' => ['text' => 'We are **here**.']],
            ],
        ]);
        self::assertSame(303, $response->getStatusCode());
        $item = $this->bySlug('about-us');
        self::assertNotNull($item);
        self::assertSame('/admin/content/page/' . $item->uuid, $response->getHeaderLine('Location'));
        self::assertSame(ContentStatus::DRAFT, $item->status);

        $html = $this->ok($client->get('/admin/content/page/' . $item->uuid));
        self::assertStringContainsString('value="Who we are"', $html);
        self::assertStringContainsString('name="revision" value="1"', $html);

        // Move the paragraph above the heading, then save and publish in one step.
        $form = ['title' => 'About us', 'slug' => 'about-us', 'revision' => '1', 'blocks' => [
            ['type' => 'heading', 'attrs' => ['level' => '2', 'text' => 'Who we are']],
            ['type' => 'paragraph', 'attrs' => ['text' => 'We are **here**.']],
        ]];
        $html = $this->ok($client->post('/admin/content/page/' . $item->uuid, $form + ['op' => 'up:1']));
        self::assertLessThan(strpos($html, 'value="Who we are"'), strpos($html, 'We are **here**.'));
        $form['blocks'] = array_reverse($form['blocks']);
        $response = $client->post('/admin/content/page/' . $item->uuid, $form + ['op' => 'save-transition:publish']);
        self::assertSame(303, $response->getStatusCode());
        $item = $this->items()->findByUuid($item->uuid);
        self::assertSame(ContentStatus::PUBLISHED, $item?->status);
        self::assertStringContainsString('“About us” is published.', $this->ok($client->get('/admin/content/page/' . $item->uuid)));

        // A stale form is refused rather than overwriting the newer revision.
        $response = $client->post('/admin/content/page/' . $item->uuid, ['title' => 'Old', 'revision' => '1', 'op' => 'save']);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('Someone else saved this item', (string) $response->getBody());

        // Translate into Arabic: a linked draft in the other language.
        $response = $client->post('/admin/content/page/' . $item->uuid . '/translate', ['language' => 'ar']);
        self::assertSame(303, $response->getStatusCode());
        $translation = $this->items()->translations($item->translationGroup)['ar'] ?? null;
        self::assertNotNull($translation);
        self::assertSame(ContentStatus::DRAFT, $translation->status);
        $html = $this->ok($client->get('/admin/content/page/' . $translation->uuid));
        self::assertStringContainsString('lang="ar" dir="rtl"', $html);
        $response = $client->post('/admin/content/page/' . $translation->uuid, ['title' => 'من نحن', 'slug' => 'من-نحن', 'revision' => (string) $translation->revisionCount, 'op' => 'save', 'blocks' => [['type' => 'paragraph', 'attrs' => ['text' => 'نحن هنا.']]]]);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('من نحن', $this->items()->findByUuid($translation->uuid)?->title);

        $html = $this->ok($client->get('/admin/content/page?language=ar'));
        self::assertStringContainsString('من نحن', $html);
        self::assertStringNotContainsString('About us', $html);

        // Preview, revisions and restoring an earlier revision.
        $html = $this->ok($client->get('/admin/content/page/' . $item->uuid . '/preview'));
        self::assertStringContainsString('<strong>here</strong>', $html);
        $html = $this->ok($client->get('/admin/content/page/' . $item->uuid . '/revisions'));
        self::assertSame(1, preg_match('#/revisions/([0-9a-f-]{36})/restore#', $html, $m));
        self::assertSame(303, $client->post('/admin/content/page/' . $item->uuid . '/revisions/' . ($m[1] ?? '') . '/restore')->getStatusCode());
        self::assertSame(3, $this->items()->findByUuid($item->uuid)?->revisionCount);
    }

    public function testTrashRestoreAndPurge(): void
    {
        [$client, $user] = $this->signedIn(SystemRoles::ADMINISTRATOR);
        $this->actAs($user);
        $item = $this->page('Old news');

        self::assertSame(303, $client->post('/admin/content/page/' . $item->uuid . '/trash')->getStatusCode());
        $html = $this->ok($client->get('/admin/content/page?status=trash'));
        self::assertStringContainsString('Old news', $html);
        self::assertStringNotContainsString('Old news', $this->ok($client->get('/admin/content/page')));
        // The editor of a trashed item shows its preview instead.
        self::assertStringEndsWith('/preview', $client->get('/admin/content/page/' . $item->uuid)->getHeaderLine('Location'));

        self::assertSame(303, $client->post('/admin/content/page/' . $item->uuid . '/restore')->getStatusCode());
        self::assertFalse($this->items()->findByUuid($item->uuid)?->isTrashed());

        $client->post('/admin/content/page/' . $item->uuid . '/trash');
        // Purging is dangerous: it needs a recent password.
        $client->startSession([
            AuthenticationService::SESSION_USER => $user->uuid,
            AuthenticationService::SESSION_FINGERPRINT => $user->sessionFingerprint(),
            AuthenticationService::SESSION_AUTHENTICATED_AT => $this->clock()->now()->getTimestamp() - 3600,
        ]);
        $response = $client->post('/admin/content/page/' . $item->uuid . '/purge');
        self::assertStringStartsWith('/sudo?next=', $response->getHeaderLine('Location'));
        self::assertNotNull($this->items()->findByUuid($item->uuid));
    }

    public function testAuthorsCannotEditOrPublishOtherPeoplesPages(): void
    {
        $owner = $this->createUser('owner@example.test', [SystemRoles::AUTHOR]);
        $this->actAs($owner);
        $item = $this->page('Owned page');
        [$client] = $this->signedIn(SystemRoles::AUTHOR, 'other-author@example.test');

        // The editor of someone else's item falls back to the read-only preview.
        self::assertStringEndsWith('/preview', $client->get('/admin/content/page/' . $item->uuid)->getHeaderLine('Location'));
        self::assertSame(403, $client->post('/admin/content/page/' . $item->uuid, ['title' => 'Mine now', 'revision' => '1', 'op' => 'save'])->getStatusCode());
        self::assertSame(403, $client->post('/admin/content/page/' . $item->uuid . '/trash')->getStatusCode());
        $client->post('/admin/content/page/' . $item->uuid . '/transition', ['transition' => 'publish']);
        self::assertSame(ContentStatus::DRAFT, $this->items()->findByUuid($item->uuid)?->status);

        // Contributors can create but only submit for review.
        [$contributor] = $this->signedIn(SystemRoles::CONTRIBUTOR);
        $client = $contributor;
        $client->post('/admin/content/post', ['language' => 'en', 'title' => 'My post', 'op' => 'save']);
        $post = $this->bySlug('my-post');
        self::assertNotNull($post);
        $html = $this->ok($client->get('/admin/content/post/' . $post->uuid));
        self::assertStringContainsString('value="save-transition:submit"', $html);
        self::assertStringNotContainsString('value="save-transition:publish"', $html);
        self::assertStringNotContainsString('id="schedule-heading"', $html);
    }

    public function testCustomFieldsTermsAndRepeaterRows(): void
    {
        [$client, $user] = $this->signedIn(SystemRoles::ADMINISTRATOR);

        // A field group for posts with a text field and a repeater.
        $response = $client->post('/admin/schema/field-groups', ['key' => 'event', 'name' => ['en' => 'Event', 'ar' => 'فعالية'], 'types' => ['post'], 'position' => 'main', 'sort' => '0', 'op' => 'field-add', 'fields' => [
            ['key' => 'venue', 'type' => 'text', 'label' => ['en' => 'Venue'], 'translatable' => '1'],
        ]]);
        $html = $this->ok($response);
        self::assertStringContainsString('data-focus="field-row-1"', $html);
        $response = $client->post('/admin/schema/field-groups', ['key' => 'event', 'name' => ['en' => 'Event', 'ar' => 'فعالية'], 'types' => ['post'], 'position' => 'main', 'sort' => '0', 'op' => 'save', 'fields' => [
            ['key' => 'venue', 'type' => 'text', 'label' => ['en' => 'Venue', 'ar' => 'المكان'], 'translatable' => '1'],
            ['key' => 'speakers', 'type' => 'repeater', 'label' => ['en' => 'Speakers'], 'translatable' => '1', 'config' => '{"fields": [{"key": "name", "type": "text", "label": {"en": "Name"}}]}'],
            ['key' => 'bad', 'type' => 'select', 'label' => ['en' => 'Bad'], 'translatable' => '1', 'config' => '[1, 2]'],
        ]]);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('href="#field-row-2"', (string) $response->getBody());
        $response = $client->post('/admin/schema/field-groups', ['key' => 'event', 'name' => ['en' => 'Event'], 'types' => ['post'], 'position' => 'main', 'sort' => '0', 'op' => 'save', 'fields' => [
            ['key' => 'venue', 'type' => 'text', 'label' => ['en' => 'Venue'], 'translatable' => '1'],
            ['key' => 'speakers', 'type' => 'repeater', 'label' => ['en' => 'Speakers'], 'translatable' => '0', 'config' => '{"fields": [{"key": "name", "type": "text", "label": {"en": "Name"}}]}'],
        ]]);
        self::assertSame('/admin/schema/field-groups/event', $response->getHeaderLine('Location'));
        $html = $this->ok($client->get('/admin/schema/field-groups/event'));
        self::assertMatchesRegularExpression('#id="fields-1-translatable" name="fields\[1\]\[translatable\]" value="1">#', $html, 'The unchecked translatable box stays unchecked');

        // A category term in English.
        $response = $client->post('/admin/taxonomies/category/terms', ['language' => 'en', 'name' => 'Events']);
        self::assertSame(303, $response->getStatusCode());
        $category = $this->app->make(TaxonomyRepository::class)->find('category');
        self::assertNotNull($category);
        $terms = $this->app->make(TaxonomyRepository::class)->terms($category->id, 'en');
        self::assertCount(1, $terms);

        // The post editor shows the fields; a repeater row is added without saving.
        $html = $this->ok($client->get('/admin/content/post/new?language=en'));
        self::assertStringContainsString('name="fields[venue]"', $html);
        self::assertStringContainsString('value="row-add:speakers"', $html);
        $html = $this->ok($client->post('/admin/content/post', ['language' => 'en', 'title' => 'Launch', 'op' => 'row-add:speakers', 'fields' => ['venue' => 'Hall A']]));
        self::assertStringContainsString('name="fields[speakers][0][name]"', $html);
        self::assertStringContainsString('data-focus="row-speakers-0"', $html);

        $response = $client->post('/admin/content/post', ['language' => 'en', 'title' => 'Launch', 'op' => 'save',
            'fields' => ['venue' => 'Hall A', 'speakers' => [['name' => 'Huda'], ['name' => 'Sam']]],
            'terms' => ['category' => ['', $terms[0]->uuid]],
        ]);
        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());
        $post = $this->bySlug('launch');
        self::assertNotNull($post);
        $html = $this->ok($client->get('/admin/content/post/' . $post->uuid));
        self::assertStringContainsString('value="Huda"', $html);
        self::assertMatchesRegularExpression('#value="' . $terms[0]->uuid . '" checked#', $html);

        // Removing every term is saved too.
        $response = $client->post('/admin/content/post/' . $post->uuid, ['title' => 'Launch', 'slug' => 'launch', 'revision' => (string) $post->revisionCount, 'op' => 'save', 'terms' => ['category' => ['']], 'fields' => ['venue' => 'Hall A']]);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame([], $this->app->make(TaxonomyRepository::class)->termUuidsFor($post->id)['category'] ?? []);
    }

    /**
     * ADR-032: the HTML block is offered only to holders of content.html_raw,
     * and shown read-only to everyone else.
     */
    public function testTheHtmlBlockIsOfferedOnlyWithItsPermission(): void
    {
        [$admin] = $this->signedIn(SystemRoles::ADMINISTRATOR);
        self::assertStringContainsString('<option value="html">HTML</option>', $this->ok($admin->get('/admin/content/page/new?language=en')));
        $saved = $admin->post('/admin/content/page', ['language' => 'en', 'title' => 'Hours', 'slug' => 'hours', 'op' => 'save',
            'blocks' => [['type' => 'html', 'attrs' => ['html' => '<p onclick="x()">Open daily</p>']]]]);
        self::assertSame(303, $saved->getStatusCode(), substr((string) $saved->getBody(), 0, 2000));
        $page = $this->bySlug('hours');
        self::assertNotNull($page);

        [$editor] = $this->signedIn(SystemRoles::EDITOR);
        self::assertStringNotContainsString('<option value="html">', $this->ok($editor->get('/admin/content/page/new?language=en')));
        $form = $this->ok($editor->get('/admin/content/page/' . $page->uuid));
        self::assertMatchesRegularExpression('/<textarea[^>]*name="blocks\[0\]\[attrs\]\[html\]"[^>]* readonly[^>]*>&lt;p&gt;Open daily&lt;\/p&gt;<\/textarea>/', $form);
        self::assertStringContainsString('Only users allowed to edit HTML blocks can change this.', $form);
    }

    /**
     * @return array{0: TestClient, 1: User}
     */
    private function signedIn(string $role, ?string $email = null): array
    {
        $user = $this->createUser($email ?? $role . '@example.test', [$role], twoFactor: $role === SystemRoles::SUPER_ADMIN);
        $client = $this->client();
        $this->signIn($client, $user);

        return [$client, $user];
    }

    private function ok(ResponseInterface $response): string
    {
        self::assertSame(200, $response->getStatusCode(), substr((string) $response->getBody(), 0, 3000));

        return (string) $response->getBody();
    }

    private function bySlug(string $slug): ?ContentItem
    {
        $uuid = $this->db->table('content_items')->where('slug', $slug)->value('uuid');

        return is_string($uuid) ? $this->items()->findByUuid(IdGenerator::bytesToUuid($uuid)) : null;
    }

    private function items(): ContentItemRepository
    {
        return $this->app->make(ContentItemRepository::class);
    }
}
