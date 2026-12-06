<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Database;

use Cms\Database\Row;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Row::class)]
final class RowTest extends TestCase
{
    public function testReadsTypedValues(): void
    {
        $row = ['name' => 'x', 'batch' => '12', 'n' => 7, 'neg' => '-3', 'f' => 1.5];

        self::assertSame('x', Row::string($row, 'name'));
        self::assertSame('7', Row::string($row, 'n'));
        self::assertSame(12, Row::int($row, 'batch'));
        self::assertSame(7, Row::int($row, 'n'));
        self::assertSame(-3, Row::int($row, 'neg'));
        self::assertSame(5, Row::scalarInt('5'));
    }

    public function testRejectsNonIntegerStrings(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        Row::int(['v' => '1.5'], 'v');
    }

    public function testRejectsMissingColumns(): void
    {
        $this->expectException(\UnexpectedValueException::class);
        Row::string([], 'missing');
    }
}
