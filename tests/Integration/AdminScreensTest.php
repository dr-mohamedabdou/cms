<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Admin\AdminMenu;
use Cms\Admin\Dashboard\DashboardRegistry;
use Cms\Admin\Http\AdminPage;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Backup\Backup;
use Cms\Backup\BackupService;
use Cms\Content\ContentService;
use Cms\Content\Taxonomy\TermService;
use Cms\Contracts\Auth\Actor;
use Cms\Media\FolderService;
use Cms\Media\MediaItem;
use Cms\Media\MediaService;
use Cms\Media\MediaStorage;
use Cms\Security\ActorContext;
use Cms\Tests\Support\AuthTestCase;
use Cms\Tests\Support\MediaFixtures;
use Cms\Tests\Support\TestClient;
use Cms\View\PageRenderer;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ResponseInterface;

/**
 * Every admin screen renders in both directions, fully translated, under the
 * strict CSP; the dashboard and menu follow the user's permissions.
 */
#[CoversClass(AdminPage::class)]
#[CoversClass(AdminMenu::class)]
#[CoversClass(DashboardRegistry::class)]
#[CoversClass(PageRenderer::class)]
final class AdminScreensTest extends AuthTestCase
{
    private const string KEY_PATTERN = '/(?:>|(?<!value)=")\s*((?:a11y|account|admin|api|audit|auth|backups|blocks|content|dashboard|extensions|fields|health|schema|terms|language|languages|login|management|media|notification|notifications|packs|password|roles|settings|sudo|two_factor|updates|users|validation)\.[a-z0-9_.-]*[a-z0-9_])\s*(?:<|")/';

    public function testEveryScreenRendersTranslatedInEnglishAndArabic(): void
    {
        $admin = $this->createUser('root@example.test', [SystemRoles::SUPER_ADMIN], twoFactor: true);
        foreach (['en' => 'ltr', 'ar' => 'rtl'] as $locale => $dir) {
            $this->app->make(UserRepository::class)->update($admin->id, ['admin_locale' => $locale]);
            $client = $this->client();
            $this->signIn($client, $admin);
            foreach ($this->screens($admin) as $path) {
                $response = $client->get($path);
                self::assertSame(200, $response->getStatusCode(), "$locale $path");
                $html = (string) $response->getBody();
                self::assertStringContainsString(sprintf('<html lang="%s" dir="%s"', $locale, $dir), $html, $path);
                self::assertSame([], $this->untranslated($html), "$locale $path shows translation keys");
                $this->assertCspSafe($response, $path);
                self::assertStringContainsString('id="main"', $html);
                self::assertSame(1, preg_match_all('/<h1\b/', $html), "$path has one h1");
            }
        }
    }

    public function testArabicUsesArabicDigitsAndEnglishDoesNot(): void
    {
        $admin = $this->createUser('root@example.test', [SystemRoles::SUPER_ADMIN], twoFactor: true);
        $client = $this->client();
        $this->app->make(UserRepository::class)->update($admin->id, ['admin_locale' => 'ar']);
        $this->signIn($client, $admin);
        $html = (string) $client->get('/admin/languages')->getBody();
        self::assertMatchesRegularExpression('/١٬٢٣٤٬٥٦٧٫٥/u', $html, 'The Arabic sample row uses Arabic-Indic digits');
        self::assertStringContainsString('1,234,567.5', $html, 'The English sample row keeps Western digits');
    }

    public function testMenuAndDashboardFollowPermissions(): void
    {
        $viewer = $this->createUser('viewer@example.test', [SystemRoles::VIEWER]);
        $client = $this->client();
        $this->signIn($client, $viewer);
        $html = (string) $client->get('/admin')->getBody();
        self::assertStringContainsString('Your account', $html);
        self::assertStringNotContainsString('href="/admin/users"', $html);
        self::assertStringNotContainsString('Recent activity', $html);
        self::assertStringNotContainsString('id="widget-core-health"', $html);

        $administrator = $this->createUser('admin@example.test', [SystemRoles::ADMINISTRATOR]);
        $client = $this->client();
        $this->signIn($client, $administrator);
        $html = (string) $client->get('/admin/users')->getBody();
        self::assertMatchesRegularExpression('#<a class="nav-link active" href="/admin/users" aria-current="page">#', $html);
        self::assertStringNotContainsString('href="/admin/roles"', $html, 'Administrators do not manage roles by default');
        $html = (string) $client->get('/admin')->getBody();
        self::assertStringContainsString('Recent activity', $html);
    }

    public function testSettingsAreValidatedSavedAndAudited(): void
    {
        $client = $this->signedInAs(SystemRoles::ADMINISTRATOR);
        $response = $client->post('/admin/settings', ['name' => 'Ministry Portal', 'base_url' => 'https://www.example.org', 'timezone' => 'Mars/Olympus']);
        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString('id="error-summary"', (string) $response->getBody());
        self::assertStringContainsString('aria-invalid="true"', (string) $response->getBody());

        $response = $client->post('/admin/settings', ['name' => 'Ministry Portal', 'base_url' => 'https://www.example.org', 'timezone' => 'Asia/Riyadh']);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/admin/settings', $response->getHeaderLine('Location'));
        $html = (string) $client->get('/admin/settings')->getBody();
        self::assertStringContainsString('The settings were saved.', $html);
        self::assertStringContainsString('value="Ministry Portal"', $html);
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'settings.updated')->count());
    }

    public function testAuditLogFiltersAndVerifies(): void
    {
        $client = $this->signedInAs(SystemRoles::ADMINISTRATOR);
        $client->post('/admin/settings', ['name' => 'A', 'base_url' => 'https://a.example', 'timezone' => 'UTC']);

        $html = (string) $client->get('/admin/audit?action=settings')->getBody();
        self::assertStringContainsString('settings.updated', $html);
        self::assertStringContainsString('1 entry', $html);
        $html = (string) $client->get('/admin/audit?action=auth')->getBody();
        self::assertStringNotContainsString('settings.updated', $html);

        $html = (string) $client->get('/admin/audit/verify')->getBody();
        self::assertStringContainsString('The log is intact', $html);
        $this->db->table('audit_log')->where('action', 'settings.updated')->update(['actor_label' => 'someone else']);
        $html = (string) $client->get('/admin/audit/verify')->getBody();
        self::assertStringContainsString('The log was changed', $html);
    }

    public function testTwoFactorSetupShowsAQrCodeAndHidesTheMenuWhileEnrolmentIsRequired(): void
    {
        $root = $this->createUser('root@example.test', [SystemRoles::SUPER_ADMIN]);
        $client = $this->client();
        $this->signIn($client, $root);
        $response = $client->get('/admin');
        self::assertSame('/account/2fa', $response->getHeaderLine('Location'));
        $html = (string) $client->get('/account/2fa')->getBody();
        self::assertMatchesRegularExpression('#<img class="qr-code border" src="data:image/svg\+xml;base64,[A-Za-z0-9+/=]+" width="200" height="200" alt="[^"]+">#', $html);
        self::assertStringNotContainsString('id="admin-nav"', $html);
    }

    /**
     * @return list<string>
     */
    private function screens(User $admin): array
    {
        $other = $this->createUser('other' . bin2hex(random_bytes(3)) . '@example.test', [SystemRoles::EDITOR]);
        $this->app->make(ActorContext::class)->set(Actor::system('test'));
        $suffix = bin2hex(random_bytes(3));
        $page = $this->app->make(ContentService::class)->create('page', 'en', ['title' => 'Screen ' . $suffix, 'blocks' => [
            ['type' => 'heading', 'attrs' => ['level' => '2', 'text' => 'Hello']],
            ['type' => 'columns', 'children' => [
                ['type' => 'column', 'children' => [['type' => 'paragraph', 'attrs' => ['text' => 'Left']]]],
                ['type' => 'column', 'children' => [['type' => 'table', 'attrs' => ['caption' => 'T', 'header' => '1', 'rows' => "a | b\nc | d"]]]],
            ]],
            ['type' => 'button', 'attrs' => ['text' => 'Go', 'url' => ['url' => '/contact', 'text' => ''], 'style' => 'primary']],
        ]]);
        $term = $this->app->make(TermService::class)->create('category', 'en', ['name' => 'Term ' . $suffix]);
        $base = '/admin/content/page/' . $page->uuid;
        $media = $this->app->make(MediaService::class);
        $storage = $this->app->make(MediaStorage::class);
        $upload = static function (string $name, string $bytes, string $disk = 'public', string $folder = '') use ($media, $storage): MediaItem {
            $path = $storage->temporaryFile();
            file_put_contents($path, $bytes);

            return $media->upload($path, $name, ['disk' => $disk, 'folder' => $folder]);
        };
        $folder = $this->app->make(FolderService::class)->create(['name' => 'Folder ' . $suffix]);
        $image = $upload('photo.png', MediaFixtures::png(900, 600), 'public', $folder->uuid);
        $second = $upload('second.jpg', MediaFixtures::jpeg());
        $private = $upload('minutes.pdf', MediaFixtures::pdf(), 'private');
        $mediaPage = $this->app->make(ContentService::class)->create('page', 'en', ['title' => 'Media ' . $suffix, 'blocks' => [
            ['type' => 'image', 'attrs' => ['image' => $image->uuid, 'size' => 'large', 'caption' => 'Caption']],
            ['type' => 'gallery', 'attrs' => ['images' => [$image->uuid, $second->uuid], 'columns' => '3']],
            ['type' => 'file', 'attrs' => ['file' => $second->uuid]],
        ]]);
        $mediaBase = '/admin/content/page/' . $mediaPage->uuid;
        $backups = $this->app->make(BackupService::class);
        $backups->create(Backup::DATABASE);
        $encrypted = $backups->create(Backup::FULL, Backup::MANUAL, 'a long enough passphrase', true);

        return [
            '/admin', '/admin/users', '/admin/users/invite', '/admin/users/' . $other->uuid, '/admin/users/' . $admin->uuid,
            '/admin/roles', '/admin/roles/new', '/admin/roles/editor',
            '/admin/languages', '/admin/languages/new', '/admin/languages/ar',
            '/admin/settings', '/admin/audit', '/admin/audit/verify', '/admin/system/health',
            '/admin/system/updates', '/admin/system/management', '/admin/system/backups', '/admin/system/backups/' . $encrypted->uuid . '/restore',
            '/account', '/account/notifications', '/account/2fa',
            '/admin/content', '/admin/content/page', '/admin/content/post?status=trash', '/admin/content/post/new',
            $base, $base . '/revisions', $base . '/preview',
            '/admin/taxonomies', '/admin/taxonomies/category?language=ar', '/admin/terms/' . $term->uuid,
            '/admin/schema/types', '/admin/schema/types/new', '/admin/schema/types/page',
            '/admin/schema/field-groups', '/admin/schema/field-groups/new',
            '/admin/schema/taxonomies', '/admin/schema/taxonomies/new', '/admin/schema/taxonomies/tag',
            '/admin/media', '/admin/media?kind=image&missing_alt=1', '/admin/media/upload', '/admin/media/picker?kind=image',
            '/admin/media/' . $image->uuid, '/admin/media/' . $private->uuid,
            '/admin/media/folders', '/admin/media/folders/' . $folder->uuid,
            $mediaBase, $mediaBase . '/preview',
            '/admin/extensions',
            '/admin/extensions/upload',
            '/admin/starter-packs',
            '/admin/settings/api',
            '/account/tokens',
        ];
    }

    private function signedInAs(string $role): TestClient
    {
        $client = $this->client();
        $this->signIn($client, $this->createUser($role . '@example.test', [$role], twoFactor: $role === SystemRoles::SUPER_ADMIN));

        return $client;
    }

    /**
     * @return list<string>
     */
    private function untranslated(string $html): array
    {
        // Machine values (audit actions, permission keys) are shown in <code> or monospace.
        $html = (string) preg_replace(['#<code\b[^>]*>.*?</code>#s', '#<span class="font-monospace"[^>]*>.*?</span>#s'], '', $html);
        preg_match_all(self::KEY_PATTERN, $html, $m);

        return array_values(array_unique($m[1]));
    }

    private function assertCspSafe(ResponseInterface $response, string $path): void
    {
        $csp = $response->getHeaderLine('Content-Security-Policy');
        self::assertSame(1, preg_match("/script-src 'self' 'nonce-([A-Za-z0-9+\\/=]+)'/", $csp, $nonce), $path);
        $html = (string) $response->getBody();
        self::assertStringNotContainsString(' style="', $html, "$path uses an inline style attribute");
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+="/', $html, "$path uses an inline event handler");
        preg_match_all('/<script\b[^>]*>/', $html, $scripts);
        foreach ($scripts[0] as $tag) {
            self::assertStringContainsString('nonce="' . ($nonce[1] ?? '-') . '"', $tag, $path);
        }
    }
}
