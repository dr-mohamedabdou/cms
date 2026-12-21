<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Search;

use Cms\Contracts\Search\SearchQuery;
use Cms\Search\QueryParser;
use Cms\Search\Text\SearchText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SearchTextTest extends TestCase
{
    public const string CORPUS = __DIR__ . '/../../Fixtures/search/normalization-corpus.json';

    /**
     * @return array<mixed>
     */
    public static function corpus(): array
    {
        $data = json_decode((string) file_get_contents(self::CORPUS), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        return $data;
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function normalizeCases(): iterable
    {
        foreach (self::section('normalize') as $row) {
            yield self::string($row[0]) => [self::string($row[0]), self::string($row[1])];
        }
    }

    /**
     * @return iterable<string, array{string, list<string>}>
     */
    public static function termCases(): iterable
    {
        foreach (self::section('terms') as $row) {
            self::assertIsArray($row[1]);
            yield self::string($row[0]) => [self::string($row[0]), array_values(array_map(self::string(...), $row[1]))];
        }
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function matchCases(): iterable
    {
        foreach (self::section('matches') as $row) {
            self::assertIsBool($row[2] ?? null);
            yield self::string($row[0]) . ' ? ' . self::string($row[1]) => [self::string($row[0]), self::string($row[1]), $row[2]];
        }
    }

    #[DataProvider('normalizeCases')]
    public function testNormalizesTheCorpus(string $input, string $expected): void
    {
        self::assertSame($expected, SearchText::normalize($input));
    }

    /**
     * @param list<string> $expected
     */
    #[DataProvider('termCases')]
    public function testIndexesWordsAndStems(string $input, array $expected): void
    {
        self::assertSame($expected, SearchText::terms($input));
    }

    #[DataProvider('matchCases')]
    public function testQueriesMatchAsSpecified(string $document, string $query, bool $expected): void
    {
        $parsed = QueryParser::parse($query, 'ar');
        $found = $parsed !== null && self::finds(SearchText::terms($document), $parsed);
        self::assertSame($expected, $found);
    }

    public function testQueriesAreLimited(): void
    {
        self::assertNull(QueryParser::parse('a', 'en'));
        self::assertNull(QueryParser::parse('  x ', 'en'));
        self::assertNull(QueryParser::parse(str_repeat('a', 101), 'en'));
        self::assertNull(QueryParser::parse('!! ??', 'en'), 'No words');
        $query = QueryParser::parse('one two three four five six seven eight nine ten eleven one', 'en');
        self::assertNotNull($query);
        self::assertCount(10, $query->words, 'At most 10 distinct words');
        self::assertTrue($query->prefix);
        $single = QueryParser::parse('في م', 'ar');
        self::assertNotNull($single);
        self::assertFalse($single->prefix, 'A one-letter last word is not a prefix');
    }

    public function testLongWordsAreCut(): void
    {
        self::assertSame([str_repeat('a', SearchText::MAX_WORD)], SearchText::words(str_repeat('A', 200)));
        self::assertSame([], SearchText::words("\xff\xfe"), 'Invalid UTF-8 yields no words');
    }

    /**
     * The rule every backend implements: each query word matches a term
     * exactly, by any of its forms; the last one also as a prefix.
     *
     * @param list<string> $terms
     */
    public static function finds(array $terms, SearchQuery $query): bool
    {
        $last = array_key_last($query->words);
        foreach ($query->words as $i => $variants) {
            $hit = false;
            foreach ($variants as $variant) {
                foreach ($terms as $term) {
                    if ($term === $variant || ($i === $last && $query->prefix && str_starts_with($term, $variant))) {
                        $hit = true;
                    }
                }
            }
            if (!$hit) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<array<int, mixed>>
     */
    private static function section(string $name): array
    {
        $section = self::corpus()[$name] ?? null;
        self::assertIsArray($section);
        $rows = [];
        foreach ($section as $row) {
            self::assertIsArray($row);
            $rows[] = array_values($row);
        }

        return $rows;
    }

    private static function string(mixed $value): string
    {
        self::assertIsString($value);

        return $value;
    }
}
