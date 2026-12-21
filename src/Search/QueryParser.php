<?php

declare(strict_types=1);

namespace Cms\Search;

use Cms\Contracts\Search\SearchQuery;
use Cms\Search\Text\SearchText;

/**
 * Turns what a visitor typed into a SearchQuery (ADR-034): 2 to 100
 * characters, at most 10 distinct words, the last one also a prefix when it
 * has at least 2 letters.
 *
 * @internal
 */
final class QueryParser
{
    public const int MIN_LENGTH = 2;
    public const int MAX_LENGTH = 100;
    public const int MAX_WORDS = 10;
    public const int MIN_PREFIX = 2;

    private function __construct() {}

    /**
     * @param list<string> $types
     */
    public static function parse(string $text, string $language, array $types = [], int $limit = 1000): ?SearchQuery
    {
        $text = trim($text);
        $length = mb_strlen($text);
        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            return null;
        }
        $words = array_slice(array_values(array_unique(SearchText::words($text))), 0, self::MAX_WORDS);
        if ($words === []) {
            return null;
        }
        $last = $words[array_key_last($words)];

        return new SearchQuery(
            $text,
            $language,
            array_map(SearchText::variants(...), $words),
            mb_strlen($last) >= self::MIN_PREFIX,
            $types,
            $limit,
        );
    }
}
