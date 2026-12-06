<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Content;

use Cms\Content\Json;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Json::class)]
final class JsonTest extends TestCase
{
    /**
     * Regression: MySQL's JSON type returns object keys in its own order, so
     * a save that changed nothing looked changed (and a loose == comparison
     * would treat "10" and "1e1" as equal).
     */
    public function testSameIgnoresObjectKeyOrderButNotListOrderOrTypes(): void
    {
        $stored = [['v' => 1, 'type' => 'paragraph', 'attrs' => ['text' => 'A', 'align' => 'start']]];
        $saved = [['type' => 'paragraph', 'v' => 1, 'attrs' => ['align' => 'start', 'text' => 'A']]];
        self::assertTrue(Json::same($stored, $saved));
        self::assertFalse(Json::same([['a' => 1], ['b' => 2]], [['b' => 2], ['a' => 1]]), 'List order matters');
        self::assertFalse(Json::same(['n' => '10'], ['n' => '1e1']));
        self::assertFalse(Json::same(['n' => '1'], ['n' => 1]));
    }
}
