<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Media;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Validation\ValidationException;
use Cms\Media\FolderService;
use Cms\Media\MediaQuery;
use Cms\Media\MediaRepository;
use Cms\Media\MediaStorage;
use Cms\Media\Upload\FileType;
use Cms\Tests\Support\MediaFixtures;
use PHPUnit\Framework\Attributes\Group;

#[Group('integration')]
final class MediaServicesTest extends MediaTestCase
{
    public function testGenuineFilesOfEveryTypeAreAccepted(): void
    {
        $files = [
            'photo.jpeg' => [MediaFixtures::jpeg(), 'jpg', 'image/jpeg', FileType::IMAGE],
            'chart.png' => [MediaFixtures::png(), 'png', 'image/png', FileType::IMAGE],
            'icon.gif' => [MediaFixtures::gif(), 'gif', 'image/gif', FileType::IMAGE],
            'banner.webp' => [MediaFixtures::webp(), 'webp', 'image/webp', FileType::IMAGE],
            'report.pdf' => [MediaFixtures::pdf(), 'pdf', 'application/pdf', FileType::DOCUMENT],
            'letter.docx' => [MediaFixtures::docx(), 'docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', FileType::DOCUMENT],
            'notes.txt' => ["Plain text\nمرحبا\n", 'txt', 'text/plain', FileType::DOCUMENT],
            'data.csv' => ["id,name\n1,Alpha\n2,بيتا\n", 'csv', 'text/csv', FileType::DOCUMENT],
        ];
        foreach ($files as $name => [$bytes, $extension, $mime, $kind]) {
            $item = $this->upload($name, $bytes);
            self::assertSame([$extension, $mime, $kind, MediaStorage::PUBLIC], [$item->extension, $item->mime, $item->kind, $item->disk], $name);
            self::assertFileExists($this->stored($item));
            self::assertSame($name, $item->originalName);
        }
        self::assertSame(count($files), $this->app->make(MediaRepository::class)->list(new MediaQuery())['total']);
    }

    public function testLargeImagesGetSmallerWebpVariants(): void
    {
        $item = $this->upload('wide.png', MediaFixtures::png(2000, 1000));

        self::assertSame(['thumb', 'medium', 'large'], array_keys($item->variants));
        self::assertSame([320, 160], [$item->variants['thumb']->width, $item->variants['thumb']->height]);
        self::assertSame([1600, 800], [$item->variants['large']->width, $item->variants['large']->height]);
        foreach ($item->variants as $variant) {
            self::assertSame('image/webp', $variant->mime);
            self::assertStringStartsWith(substr($item->path, 0, -4) . '.', $variant->path);
            self::assertFileExists($this->stored($item, $variant->path));
            $info = getimagesize($this->stored($item, $variant->path));
            self::assertIsArray($info);
            self::assertSame([$variant->width, $variant->height, 'image/webp'], [$info[0], $info[1], $info['mime']]);
        }

        $small = $this->upload('small.png', MediaFixtures::png(200, 100));
        self::assertSame([], $small->variants, 'Images are never enlarged.');
    }

    public function testPrivateFilesAreStoredOutsideTheWebRoot(): void
    {
        $item = $this->upload('minutes.pdf', MediaFixtures::pdf(), ['disk' => 'private']);

        $file = $this->stored($item);
        self::assertStringStartsWith($this->app->make(\Cms\Foundation\Paths::class)->storage('private/media') . '/', $file);
        self::assertStringNotContainsString('/public/', $file);
        self::assertSame($file, $this->media()->file($item->uuid)['path']);
    }

    public function testUploadPermissionsFollowTheRoles(): void
    {
        $viewer = $this->createUser('viewer@example.com', [SystemRoles::VIEWER]);
        $author = $this->createUser('author@example.com', [SystemRoles::AUTHOR]);
        $editor = $this->createUser('editor@example.com', [SystemRoles::EDITOR]);

        $this->actAs($viewer);
        $this->assertRefused(fn() => $this->upload('a.pdf', MediaFixtures::pdf()));

        $this->actAs($author);
        $own = $this->upload('own.pdf', MediaFixtures::pdf());
        $this->assertRefused(fn() => $this->upload('secret.pdf', MediaFixtures::pdf(), ['disk' => 'private']));
        self::assertSame([], array_values(array_filter($this->filesOnDisk(), static fn(string $f): bool => str_contains($f, '/storage/tmp/'))), 'A refused upload leaves no temporary file.');

        $this->actAs($editor);
        $theirs = $this->upload('editor.pdf', MediaFixtures::pdf());
        $private = $this->upload('secret.pdf', MediaFixtures::pdf(), ['disk' => 'private']);

        $this->actAs($author);
        $this->media()->update($own->uuid, ['texts' => ['en' => ['title' => 'Mine']]]);
        $this->assertRefused(fn() => $this->media()->update($theirs->uuid, ['texts' => ['en' => ['title' => 'Not mine']]]));
        $this->assertRefused(fn() => $this->media()->file($private->uuid));
        $this->assertRefused(fn() => $this->media()->delete($theirs->uuid));
        $this->media()->delete($own->uuid);

        $this->actAs($editor);
        $this->media()->update($theirs->uuid, ['texts' => ['en' => ['title' => 'Edited']]]);
        self::assertSame('Edited', $this->media()->require($theirs->uuid)->texts['en']->title);
    }

    public function testTextsAreStoredPerLanguageWithFallback(): void
    {
        $item = $this->upload('photo.jpg', MediaFixtures::jpeg());
        $item = $this->media()->update($item->uuid, ['texts' => [
            'en' => ['title' => 'Harbour', 'alt' => 'Boats in the harbour at dawn', 'caption' => "Line one\nLine two"],
            'ar' => ['title' => 'الميناء', 'alt' => '', 'caption' => ''],
        ]]);

        self::assertSame('Boats in the harbour at dawn', $item->text('ar', 'en')->alt, 'Missing Arabic alt text falls back to English.');
        self::assertSame('الميناء', $item->title('ar', 'en'));
        self::assertTrue($item->hasAltText());

        try {
            $this->media()->update($item->uuid, ['texts' => ['en' => ['alt' => str_repeat('a', 501), 'title' => "bad\u{202E}title"]]]);
            self::fail('Invalid texts were accepted.');
        } catch (ValidationException $e) {
            self::assertSame(['texts.en.title' => 'validation.invalid', 'texts.en.alt' => 'validation.too_long'], $e->errors);
        }

        $missing = $this->app->make(MediaRepository::class)->list(new MediaQuery(missingAlt: true));
        self::assertSame(0, $missing['total']);
        $this->upload('other.png', MediaFixtures::png());
        self::assertSame(1, $this->app->make(MediaRepository::class)->list(new MediaQuery(missingAlt: true))['total']);
    }

    public function testFoldersNestAndMustBeEmptyToDelete(): void
    {
        $folders = $this->app->make(FolderService::class);
        $reports = $folders->create(['name' => 'Reports']);
        $annual = $folders->create(['name' => 'Annual', 'parent' => $reports->uuid]);
        $item = $this->upload('2026.pdf', MediaFixtures::pdf(), ['folder' => $annual->uuid]);

        self::assertSame($annual->id, $item->folderId);
        $this->assertErrors(['name' => 'validation.media.folder_taken'], fn() => $folders->create(['name' => 'Annual', 'parent' => $reports->uuid]));
        $this->assertErrors(['parent' => 'validation.media.folder_parent'], fn() => $folders->update($reports->uuid, ['name' => 'Reports', 'parent' => $annual->uuid]));
        $this->assertErrors(['folder' => 'validation.media.folder_not_empty'], fn() => $folders->delete($annual->uuid));

        $parent = $reports;
        for ($i = 2; $i <= 5; ++$i) {
            $parent = $folders->create(['name' => 'Level ' . $i, 'parent' => $parent->uuid]);
        }
        $this->assertErrors(['parent' => 'validation.media.folder_depth'], fn() => $folders->create(['name' => 'Too deep', 'parent' => $parent->uuid]));

        $list = $this->app->make(MediaRepository::class)->list(new MediaQuery(folder: $annual->id));
        self::assertSame([$item->uuid], array_map(static fn($i): string => $i->uuid, $list['items']));

        $this->media()->update($item->uuid, ['folder' => '']);
        $folders->delete($annual->uuid);
        self::assertNull($this->app->make(MediaRepository::class)->findFolder($annual->uuid));
    }

    public function testMediaUsedByContentCannotBeDeleted(): void
    {
        $image = $this->upload('hero.jpg', MediaFixtures::jpeg());
        $file = $this->upload('brochure.pdf', MediaFixtures::pdf());
        $page = $this->page('About us', 'en', ['blocks' => [
            ['type' => 'image', 'attrs' => ['image' => $image->uuid, 'size' => 'large']],
            ['type' => 'file', 'attrs' => ['file' => $file->uuid, 'text' => 'Our brochure']],
        ]]);

        $this->assertErrors(['media' => 'validation.media.in_use'], fn() => $this->media()->delete($image->uuid));
        $usage = $this->app->make(MediaRepository::class)->contentUsage($image->id);
        self::assertSame([[$page->uuid, 'About us']], array_map(static fn(array $u): array => [$u['uuid'], $u['title']], $usage));

        // A new revision without the file releases it.
        $this->content()->save($page->uuid, ['revision' => 1, 'title' => 'About us', 'blocks' => [
            ['type' => 'image', 'attrs' => ['image' => $image->uuid, 'size' => 'large']],
        ]]);
        $this->media()->delete($file->uuid);
        self::assertNull($this->app->make(MediaRepository::class)->find($file->uuid));
        self::assertFileDoesNotExist($this->stored($file));

        // Purging the page releases the image.
        $this->service(\Cms\Content\Item\TrashService::class)->trash($page->uuid);
        $this->service(\Cms\Content\Item\TrashService::class)->purge($page->uuid);
        $this->media()->delete($image->uuid);
        self::assertSame([], $this->filesOnDisk());
    }

    public function testContentAcceptsOnlyExistingPublicMediaOfTheRightKind(): void
    {
        $pdf = $this->upload('brochure.pdf', MediaFixtures::pdf());
        $private = $this->upload('photo.png', MediaFixtures::png(), ['disk' => 'private']);
        $image = $this->upload('photo.jpg', MediaFixtures::jpeg());

        foreach ([$pdf->uuid, $private->uuid, '0190a1b2-c3d4-7e5f-8a9b-0c1d2e3f4a5b', 'not-a-uuid'] as $uuid) {
            $this->assertErrors(['blocks.0.attrs.image' => 'validation.media.reference'], fn() => $this->page('Bad ' . $uuid, 'en', ['blocks' => [['type' => 'image', 'attrs' => ['image' => $uuid, 'size' => 'large']]]]));
        }
        $this->assertErrors(['blocks.0.attrs.images' => 'validation.media.gallery_min'], fn() => $this->page('Gallery', 'en', ['blocks' => [['type' => 'gallery', 'attrs' => ['images' => $image->uuid, 'columns' => '3']]]]));

        $other = $this->upload('second.png', MediaFixtures::png());
        $page = $this->page('Gallery', 'en', ['blocks' => [['type' => 'gallery', 'attrs' => ['images' => $image->uuid . "\n" . strtoupper($other->uuid), 'columns' => '3']]]]);
        $revision = $this->content()->currentRevision($page);
        self::assertNotNull($revision);
        // Compared field by field: MySQL's JSON type does not keep object key order.
        self::assertCount(1, $revision->blocks);
        $block = $revision->blocks[0];
        self::assertSame('gallery', $block['type'] ?? null);
        self::assertSame(1, $block['v'] ?? null);
        self::assertIsArray($block['attrs'] ?? null);
        self::assertSame([$image->uuid, $other->uuid], $block['attrs']['images'] ?? null, 'UUIDs are normalized and kept in order.');
        self::assertSame('3', $block['attrs']['columns'] ?? null);
        self::assertCount(2, $block['attrs']);
    }

    private function assertRefused(\Closure $action): void
    {
        try {
            $action();
            self::fail('The action was allowed.');
        } catch (AuthorizationException) {
            $this->addToAssertionCount(1);
        }
    }

    /**
     * @param array<string, string> $errors
     */
    private function assertErrors(array $errors, \Closure $action): void
    {
        try {
            $action();
            self::fail('The action was accepted.');
        } catch (ValidationException $e) {
            self::assertSame($errors, $e->errors);
        }
    }
}
