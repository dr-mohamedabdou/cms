<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Tools;

use Cms\Tools\I18n\ReviewExport;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewExport::class)]
final class ReviewExportTest extends TestCase
{
    public function testEveryCatalogueIsExportedWithGapsMarked(): void
    {
        $root = sys_get_temp_dir() . '/cms-review-' . bin2hex(random_bytes(4));
        foreach (['resources/lang/en', 'resources/lang/ar', 'extensions/plugins/notes/lang'] as $directory) {
            mkdir($root . '/' . $directory, 0o777, true);
        }
        file_put_contents($root . '/resources/lang/en/messages.php', "<?php return ['b' => 'Bee', 'a' => 'Ay'];");
        file_put_contents($root . '/resources/lang/ar/messages.php', "<?php return ['a' => 'أ', 'c' => 'ج'];");
        file_put_contents($root . '/extensions/plugins/notes/lang/en.json', '{"notes.title": "=Notes"}');

        self::assertSame([
            ['core', 'a', 'Ay', 'ar', 'أ', '', '', ''],
            ['core', 'b', 'Bee', 'ar', '', '', '', 'MISSING in ar'],
            ['core', 'c', '', 'ar', 'ج', '', '', 'MISSING in en'],
            ['plugin:notes', 'notes.title', '=Notes', 'ar', '', '', '', 'MISSING in ar'],
        ], ReviewExport::rows($root, 'ar'));
        self::assertSame("plugin:notes,notes.title,'=Notes\n", ReviewExport::line(['plugin:notes', 'notes.title', '=Notes']));
    }

    public function testTheShippedCataloguesHaveNoGaps(): void
    {
        $gaps = array_filter(ReviewExport::rows(dirname(__DIR__, 3), 'ar'), static fn(array $row): bool => $row[7] !== '');

        self::assertSame([], array_values($gaps));
    }

    public function testEnglishCannotBeTheReviewLanguage(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ReviewExport::rows(dirname(__DIR__, 3), 'en');
    }
}
