<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Media;

use Cms\Extension\Runtime\Services\MediaAccessService;
use Cms\Tests\Support\MediaFixtures;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * ADR-040: plugins read public media items only.
 */
#[CoversClass(MediaAccessService::class)]
final class PluginMediaAccessTest extends MediaTestCase
{
    public function testPluginsSeePublicItemsOnly(): void
    {
        $pdf = $this->upload('Annual report.pdf', MediaFixtures::pdf());
        $photo = $this->upload('photo.png', MediaFixtures::png(40, 30));
        $private = $this->upload('salaries.pdf', MediaFixtures::pdf(), ['disk' => 'private']);
        $access = new MediaAccessService($this->app);

        $file = $access->find(strtoupper($pdf->uuid), 'en');
        self::assertNotNull($file);
        self::assertSame(['uuid', 'kind', 'extension', 'mime', 'size', 'url', 'title', 'alt', 'width', 'height'], array_keys($file));
        self::assertSame([$pdf->uuid, 'document', 'pdf', 'application/pdf', strlen(MediaFixtures::pdf()), null], [$file['uuid'], $file['kind'], $file['extension'], $file['mime'], $file['size'], $file['width']]);
        self::assertStringStartsWith('http', $file['url']);
        self::assertStringContainsString('/media/', $file['url']);

        $image = $access->find($photo->uuid, 'ar');
        self::assertSame(['image', 40, 30], [$image['kind'] ?? null, $image['width'] ?? null, $image['height'] ?? null]);

        self::assertNull($access->find($private->uuid, 'en'), 'Private items are never returned.');
        self::assertNull($access->find('01890000-0000-7000-8000-000000000000', 'en'));
        self::assertNull($access->find('../../etc/passwd', 'en'));
    }
}
