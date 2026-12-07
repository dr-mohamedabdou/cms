<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Media;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Media\MediaQuery;
use Cms\Media\MediaRepository;
use Cms\Tests\Support\MediaFixtures;
use Cms\Tests\Support\TestClient;
use Nyholm\Psr7\UploadedFile;
use PHPUnit\Framework\Attributes\Group;
use Psr\Http\Message\ResponseInterface;

/**
 * The media library over HTTP, and the Phase 7 exit criterion that private
 * files are inaccessible without permission (ADR-026).
 */
#[Group('integration')]
final class MediaAdminTest extends MediaTestCase
{
    public function testAnEditorUploadsDescribesAndDeletesFiles(): void
    {
        $editor = $this->createUser('editor@example.com', [SystemRoles::EDITOR]);
        $client = $this->client();
        $this->signIn($client, $editor);
        self::assertSame(200, $client->get('/admin/media/upload')->getStatusCode());

        $response = $this->postFiles($client, ['disk' => 'public', 'folder' => ''], ['photo.png' => MediaFixtures::png(1000, 500)]);
        self::assertSame(303, $response->getStatusCode());
        $item = $this->only();
        self::assertSame('/admin/media/' . $item->uuid, $response->getHeaderLine('Location'));
        self::assertSame(['thumb', 'medium'], array_keys($item->variants));

        $client->get('/admin/media/' . $item->uuid);
        $response = $client->post('/admin/media/' . $item->uuid, ['texts' => [
            'en' => ['title' => 'Harbour', 'alt' => 'Boats at dawn', 'caption' => ''],
            'ar' => ['title' => 'الميناء', 'alt' => 'قوارب عند الفجر', 'caption' => ''],
        ], 'folder' => '']);
        self::assertSame(303, $response->getStatusCode());
        $html = (string) $client->get('/admin/media?q=Harbour')->getBody();
        self::assertStringContainsString('Harbour', $html);
        self::assertStringContainsString('/media/' . $item->path, (string) $client->get('/admin/media/' . $item->uuid)->getBody());

        // Mixed batch: the good file is stored, the bad one is reported by name.
        $response = $this->postFiles($client, ['disk' => 'public', 'folder' => ''], ['report.pdf' => MediaFixtures::pdf(), 'shell.php.jpg' => '<?php echo 1;']);
        self::assertSame(422, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('shell.php.jpg', $html);
        self::assertStringContainsString('content does not match its type', $html);
        self::assertSame(2, $this->app->make(MediaRepository::class)->list(new MediaQuery())['total']);

        $client->get('/admin/media/' . $item->uuid);
        self::assertSame(303, $client->post('/admin/media/' . $item->uuid . '/delete')->getStatusCode());
        self::assertNull($this->app->make(MediaRepository::class)->find($item->uuid));
        self::assertFileDoesNotExist($this->stored($item));
    }

    public function testDeletingAsksForThePasswordAgain(): void
    {
        $editor = $this->createUser('editor@example.com', [SystemRoles::EDITOR]);
        $item = $this->upload('report.pdf', MediaFixtures::pdf());
        $client = $this->client();
        $client->startSession([
            \Cms\Auth\AuthenticationService::SESSION_USER => $editor->uuid,
            \Cms\Auth\AuthenticationService::SESSION_FINGERPRINT => $editor->sessionFingerprint(),
            \Cms\Auth\AuthenticationService::SESSION_AUTHENTICATED_AT => $this->clock()->now()->getTimestamp(),
        ]);
        $response = $client->post('/admin/media/' . $item->uuid . '/delete');
        self::assertSame(303, $response->getStatusCode());
        self::assertStringStartsWith('/sudo?next=', $response->getHeaderLine('Location'));
        self::assertNotNull($this->app->make(MediaRepository::class)->find($item->uuid));
    }

    public function testPrivateFilesAreInaccessibleWithoutPermission(): void
    {
        $item = $this->upload('board-minutes.pdf', MediaFixtures::pdf(), ['disk' => 'private']);
        $image = $this->upload('plan.png', MediaFixtures::png(900, 600), ['disk' => 'private']);
        $file = '/admin/media/' . $item->uuid . '/file';

        // Outside the web root, so the web server cannot serve it directly.
        self::assertFalse(str_starts_with($this->stored($item), $this->app->make(\Cms\Foundation\Paths::class)->public() . '/'));

        $anonymous = $this->client();
        $response = $anonymous->get($file);
        self::assertSame(303, $response->getStatusCode());
        self::assertStringStartsWith('/login', $response->getHeaderLine('Location'));

        foreach ([SystemRoles::VIEWER, SystemRoles::CONTRIBUTOR, SystemRoles::AUTHOR] as $role) {
            $client = $this->client();
            $this->signIn($client, $this->createUser($role . '@example.com', [$role]));
            foreach ([$file, '/admin/media/' . $image->uuid . '/file/thumb', '/admin/media/' . $item->uuid] as $path) {
                self::assertSame(403, $client->get($path)->getStatusCode(), "$role $path");
            }
            self::assertStringNotContainsString($item->uuid, (string) $client->get('/admin/media')->getBody(), "$role sees the private item in the list");
            self::assertStringNotContainsString($image->uuid, (string) $client->get('/admin/media/picker')->getBody());
        }

        $editor = $this->client();
        $this->signIn($editor, $this->createUser('editor@example.com', [SystemRoles::EDITOR]));
        $response = $editor->get($file);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(MediaFixtures::pdf(), (string) $response->getBody());
        self::assertSame('application/pdf', $response->getHeaderLine('Content-Type'));
        self::assertSame("attachment; filename=\"board-minutes.pdf\"; filename*=UTF-8''board-minutes.pdf", $response->getHeaderLine('Content-Disposition'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('private, no-store', $response->getHeaderLine('Cache-Control'));
        self::assertStringContainsString('sandbox', $response->getHeaderLine('Content-Security-Policy'));

        $thumb = $editor->get('/admin/media/' . $image->uuid . '/file/thumb');
        self::assertSame(200, $thumb->getStatusCode());
        self::assertSame('image/webp', $thumb->getHeaderLine('Content-Type'));
        self::assertStringStartsWith('inline;', $thumb->getHeaderLine('Content-Disposition'));
        self::assertSame(404, $editor->get('/admin/media/' . $image->uuid . '/file/huge')->getStatusCode());
        self::assertSame(404, $editor->get('/admin/media/00000000-0000-4000-8000-000000000000/file')->getStatusCode());
    }

    public function testContentShowsMediaOnlyFromThePublicDisk(): void
    {
        $image = $this->upload('hero.jpg', MediaFixtures::jpeg(1000, 600));
        $image = $this->media()->update($image->uuid, ['texts' => ['en' => ['alt' => 'A hero image', 'caption' => 'Hero caption']]]);
        $file = $this->upload('guide.pdf', MediaFixtures::pdf());
        $page = $this->page('Media page', 'en', ['blocks' => [
            ['type' => 'image', 'attrs' => ['image' => $image->uuid, 'size' => 'large']],
            ['type' => 'file', 'attrs' => ['file' => $file->uuid, 'text' => '']],
        ]]);
        $editor = $this->client();
        $this->signIn($editor, $this->createUser('editor@example.com', [SystemRoles::EDITOR]));
        $html = (string) $editor->get('/admin/content/page/' . $page->uuid . '/preview')->getBody();

        self::assertStringContainsString('src="http://localhost/media/' . $image->path . '"', $html);
        self::assertStringContainsString('alt="A hero image"', $html);
        self::assertStringContainsString('<figcaption>Hero caption</figcaption>', $html);
        self::assertStringContainsString(' 320w', $html, 'The srcset lists the variants.');
        self::assertStringContainsString('href="http://localhost/media/' . $file->path . '" download>guide.pdf</a>', $html);
        self::assertStringContainsString('(PDF, ', $html);
    }

    /**
     * @param array<string, string> $fields
     * @param array<string, string> $files name => bytes
     */
    private function postFiles(TestClient $client, array $fields, array $files): ResponseInterface
    {
        $uploads = [];
        foreach ($files as $name => $bytes) {
            $path = (string) tempnam(sys_get_temp_dir(), 'cms-upload');
            file_put_contents($path, $bytes);
            $uploads[] = new UploadedFile($path, strlen($bytes), UPLOAD_ERR_OK, $name, 'application/octet-stream');
        }
        $request = $client->request('POST', '/admin/media')
            ->withParsedBody($fields + ['_csrf' => $client->csrfToken()])
            ->withUploadedFiles(['files' => $uploads]);

        return $client->send($request);
    }

    private function only(): \Cms\Media\MediaItem
    {
        $items = $this->app->make(MediaRepository::class)->list(new MediaQuery())['items'];
        self::assertCount(1, $items);

        return $items[0];
    }
}
