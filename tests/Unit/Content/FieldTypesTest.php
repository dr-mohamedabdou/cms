<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Content;

use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Validation\ValidationException;
use PHPUnit\Framework\TestCase;

final class FieldTypesTest extends TestCase
{
    /**
     * @param array<string, mixed> $config
     */
    private static function normalize(string $type, mixed $input, array $config = [], bool $required = false): mixed
    {
        return ContentFixtures::normalizer()->normalizeAll([new FieldDefinition('f', $type, [], [], $config, $required)], ['f' => $input], 'en', new \DateTimeZone('Asia/Riyadh'))['f'];
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function error(string $type, mixed $input, array $config = [], bool $required = false): string
    {
        try {
            self::normalize($type, $input, $config, $required);
        } catch (ValidationException $e) {
            return implode(',', array_map(static fn(string $k, string $v): string => $k . '=' . $v, array_keys($e->errors), $e->errors));
        }
        self::fail('No validation error.');
    }

    public function testText(): void
    {
        self::assertSame('Hello', self::normalize('text', '  Hello '));
        self::assertSame('f=validation.required', self::error('text', ' ', [], true));
        self::assertSame('f=validation.too_long', self::error('text', str_repeat('a', 11), ['max_length' => 10]));
        self::assertSame('f=validation.invalid', self::error('text', "a\nb"));
        self::assertSame('f=validation.invalid', self::error('text', "a\u{202E}b"));
        self::assertSame('f=validation.invalid', self::error('text', ['x']));
        self::assertSame("a\nb", self::normalize('textarea', "a\r\nb"));
    }

    public function testRichTextRejectsUnsafeLinks(): void
    {
        self::assertSame('[ok](/a)', self::normalize('rich_text', '[ok](/a)'));
        self::assertSame('f=validation.content.link_target', self::error('rich_text', '[bad](javascript:alert(1))'));
    }

    public function testNumber(): void
    {
        self::assertSame(42, self::normalize('number', '42'));
        self::assertSame(-1.5, self::normalize('number', '-1.5'));
        self::assertSame(123, self::normalize('number', '١٢٣'));
        self::assertNull(self::normalize('number', ''));
        self::assertSame('f=validation.content.number', self::error('number', '1e9'));
        self::assertSame('f=validation.content.integer', self::error('number', '1.5', ['integer' => true]));
        self::assertSame('f=validation.content.number_range', self::error('number', '11', ['max' => 10]));
    }

    public function testBooleanAndRequired(): void
    {
        self::assertTrue(self::normalize('boolean', '1'));
        self::assertFalse(self::normalize('boolean', null));
        self::assertSame('f=validation.required', self::error('boolean', null, [], true));
    }

    public function testDatesAreStrictAndDateTimesStoredInUtc(): void
    {
        self::assertSame('2026-02-28', self::normalize('date', '2026-02-28'));
        self::assertSame('f=validation.content.date', self::error('date', '2026-02-30'));
        self::assertSame('2026-12-06T21:30:00Z', self::normalize('datetime', '2026-12-07T00:30'));
        self::assertSame('2026-12-06T21:30:00Z', self::normalize('datetime', '2026-12-06T21:30:00Z'));
        self::assertSame('f=validation.content.datetime', self::error('datetime', 'tomorrow'));
    }

    public function testSelects(): void
    {
        $config = ['options' => [['value' => 'a', 'label' => ['en' => 'A']], ['value' => 'b', 'label' => ['en' => 'B']]]];
        self::assertSame('b', self::normalize('select', 'b', $config));
        self::assertSame('f=validation.invalid', self::error('select', 'c', $config));
        self::assertSame(['a', 'b'], self::normalize('multi_select', ['b', 'a', 'a'], $config));
        self::assertSame('f=validation.invalid', self::error('multi_select', ['z'], $config));
    }

    public function testLinkAndColor(): void
    {
        self::assertSame(['url' => 'https://example.com', 'text' => 'Go'], self::normalize('link', ['url' => 'https://example.com', 'text' => 'Go']));
        self::assertNull(self::normalize('link', ['url' => '', 'text' => '']));
        self::assertSame('f.url=validation.content.link_target', self::error('link', ['url' => 'javascript:x', 'text' => '']));
        self::assertSame('#aabbcc', self::normalize('color', '#AABBCC'));
        self::assertSame('f=validation.content.color', self::error('color', 'red'));
    }

    public function testGroupAndRepeaterReportNestedPaths(): void
    {
        $fields = ['fields' => [
            ['key' => 'name', 'type' => 'text', 'required' => true],
            ['key' => 'age', 'type' => 'number'],
        ]];
        self::assertSame(['name' => 'Huda', 'age' => 30], self::normalize('group', ['name' => 'Huda', 'age' => '30'], $fields));
        self::assertSame('f.name=validation.required', self::error('group', ['age' => '3'], $fields));
        self::assertSame(
            [['name' => 'A', 'age' => null], ['name' => 'B', 'age' => 2]],
            self::normalize('repeater', ['5' => ['name' => 'A'], '9' => ['name' => 'B', 'age' => '2']], $fields),
        );
        self::assertSame('f.1.name=validation.required', self::error('repeater', [['name' => 'A'], ['name' => '']], $fields));
        self::assertSame('f=validation.content.too_many', self::error('repeater', [['name' => 'A'], ['name' => 'B']], $fields + ['max' => 1]));
    }

    public function testNestingDepthIsLimited(): void
    {
        $leaf = ['key' => 'x', 'type' => 'text'];
        $config = ['fields' => [['key' => 'a', 'type' => 'group', 'config' => ['fields' => [['key' => 'b', 'type' => 'group', 'config' => ['fields' => [['key' => 'c', 'type' => 'group', 'config' => ['fields' => [$leaf]]]]]]]]]]];
        self::assertSame('f.a.b.c=validation.content.too_deep', self::error('group', [], $config));
    }

    public function testUnknownTypeIsAnError(): void
    {
        self::assertSame('f=validation.content.unknown_type', self::error('vendor/missing', 'x'));
    }

    public function testConfigValidation(): void
    {
        $fields = ContentFixtures::fields();
        self::assertSame([], $fields->get('text')->validateConfig(['max_length' => 100]));
        self::assertSame(['max_length' => 'validation.invalid'], $fields->get('text')->validateConfig(['max_length' => 5000]));
        self::assertSame(['options' => 'validation.content.options'], $fields->get('select')->validateConfig(['options' => []]));
        self::assertSame(['max' => 'validation.content.number_range'], $fields->get('number')->validateConfig(['min' => 5, 'max' => 1]));
    }
}
