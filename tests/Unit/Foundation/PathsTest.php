<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Foundation;

use Cms\Foundation\Paths;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Paths::class)]
final class PathsTest extends TestCase
{
    public function testSiteRootDefaultsToCodeRoot(): void
    {
        $paths = Paths::detect('/opt/cms/');

        self::assertSame('/opt/cms', $paths->codeRoot);
        self::assertSame('/opt/cms', $paths->siteRoot);
        self::assertSame('/opt/cms/public', $paths->publicPath);
        self::assertSame('/opt/cms/config/app.php', $paths->config('app.php'));
        self::assertSame('/opt/cms/storage/logs', $paths->logs());
    }

    public function testCodeAndSiteRootsCanBeSeparated(): void
    {
        $paths = Paths::detect('/opt/cms-core', '/home/site/public_html', '/home/site/cms');

        self::assertSame('/opt/cms-core/config/defaults/app.php', $paths->defaultConfig('app.php'));
        self::assertSame('/opt/cms-core/database/migrations', $paths->migrations());
        self::assertSame('/home/site/cms/config/app.php', $paths->config('app.php'));
        self::assertSame('/home/site/cms/storage/cache/routes', $paths->cache('routes'));
        self::assertSame('/home/site/cms/extensions/plugins', $paths->extensions('plugins'));
        self::assertSame('/home/site/public_html/media/2026/12', $paths->media('2026/12'));
    }

    public function testTraversalIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Paths::detect('/opt/cms')->storage('../config/app.php');
    }
}
