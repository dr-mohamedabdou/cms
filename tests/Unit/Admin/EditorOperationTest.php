<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Admin;

use Cms\Admin\Content\EditorOperation;
use Cms\Tests\Unit\Content\ContentFixtures;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(EditorOperation::class)]
final class EditorOperationTest extends TestCase
{
    public function testNewBlocksStartValid(): void
    {
        $operations = new EditorOperation(ContentFixtures::blocks());
        // Regression: a new heading had no level, so it failed validation untouched.
        self::assertSame('2', $operations->newBlock('heading')['attrs']['level']);
        self::assertSame('primary', $operations->newBlock('button')['attrs']['style']);
        $columns = $operations->newBlock('columns');
        self::assertCount(2, $columns['children']);
        self::assertSame('column', $columns['children'][0]['type']);
        $normalized = ContentFixtures::blockNormalizer()->normalize([['type' => 'heading', 'attrs' => $operations->newBlock('heading')['attrs'] + ['text' => 'Hi']]], 'en', new \DateTimeZone('UTC'));
        self::assertSame([['type' => 'heading', 'attrs' => ['level' => '2', 'text' => 'Hi']]], array_map(static fn(array $b): array => array_intersect_key($b, ['type' => 1, 'attrs' => 1]), $normalized));
    }

    public function testBlocksAreAddedMovedAndRemovedWithFocusFollowing(): void
    {
        $operations = new EditorOperation(ContentFixtures::blocks());
        $blocks = [['type' => 'paragraph', 'attrs' => ['text' => 'A'], 'children' => []], ['type' => 'paragraph', 'attrs' => ['text' => 'B'], 'children' => []]];

        $result = $operations->apply('add:root', $blocks, [], ['root' => 'separator']);
        self::assertSame([...$blocks, ['type' => 'separator', 'attrs' => [], 'children' => []]], $result['blocks']);
        self::assertSame('block-2', $result['focus']);

        $result = $operations->apply('up:1', $blocks, [], []);
        self::assertSame([$blocks[1], $blocks[0]], $result['blocks']);
        self::assertSame('block-0', $result['focus']);

        $result = $operations->apply('remove:0', [$blocks[0]], [], []);
        self::assertSame([], $result['blocks']);
        self::assertSame('blocks-heading', $result['focus']);

        // Unknown types and malformed paths change nothing.
        self::assertCount(2, $operations->apply('add:root', $blocks, [], ['root' => 'script'])['blocks']);
        self::assertCount(2, $operations->apply('remove:../0', $blocks, [], [])['blocks']);
    }

    public function testRepeaterRows(): void
    {
        $operations = new EditorOperation(ContentFixtures::blocks());
        $fields = ['speakers' => [['name' => 'A'], ['name' => 'B']]];
        self::assertSame(['speakers' => [...$fields['speakers'], []]], $operations->apply('row-add:speakers', [], $fields, [])['fields']);
        $result = $operations->apply('row-down:speakers.0', [], $fields, []);
        self::assertSame(['speakers' => [['name' => 'B'], ['name' => 'A']]], $result['fields']);
        self::assertSame('row-speakers-1', $result['focus']);
        $result = $operations->apply('row-remove:speakers.1', [], $fields, []);
        self::assertSame(['speakers' => [['name' => 'A']]], $result['fields']);
        self::assertSame('field-speakers', $result['focus']);
    }
}
