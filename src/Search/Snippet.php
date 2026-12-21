<?php

declare(strict_types=1);

namespace Cms\Search;

use Cms\Contracts\Search\SearchQuery;
use Cms\Search\Text\SearchText;

/**
 * The words around a result's first match, as segments that templates print
 * escaped, wrapping marked ones in <mark> (ADR-034). Matching uses the same
 * pipeline as the index, so "مستشفى" is marked for the query "مستشفي".
 *
 * @internal
 */
final class Snippet
{
    public const int WORDS = 32;

    /** Words shown before the first match. */
    private const int LEAD = 8;

    private function __construct() {}

    /**
     * A window of about WORDS words around the first match (or the start of
     * the text when nothing matches), with an ellipsis where it was cut.
     *
     * @return list<array{text: string, mark: bool}>
     */
    public static function around(string $text, ?SearchQuery $query, int $words = self::WORDS): array
    {
        $tokens = self::tokens($text);
        $wordIndexes = array_keys(array_filter($tokens, static fn(array $token): bool => $token['word']));
        if ($wordIndexes === []) {
            return [];
        }
        $first = 0;
        foreach ($wordIndexes as $n => $index) {
            if ($query !== null && self::matches($tokens[$index]['text'], $query)) {
                $first = $n;
                break;
            }
        }
        $startWord = max(0, $first - self::LEAD);
        $endWord = min(count($wordIndexes) - 1, $startWord + $words - 1);
        $startWord = max(0, min($startWord, $endWord - $words + 1));
        $segments = [];
        if ($startWord > 0) {
            $segments[] = ['text' => '… ', 'mark' => false];
        }
        // Punctuation before the first word and after the last stays when the window reaches them.
        $from = $startWord === 0 ? 0 : $wordIndexes[$startWord];
        $to = $endWord === count($wordIndexes) - 1 ? count($tokens) - 1 : $wordIndexes[$endWord];
        foreach (array_slice($tokens, $from, $to - $from + 1) as $token) {
            $segments[] = ['text' => $token['text'], 'mark' => $token['word'] && $query !== null && self::matches($token['text'], $query)];
        }
        if ($endWord < count($wordIndexes) - 1) {
            $segments[] = ['text' => ' …', 'mark' => false];
        }

        return self::merge($segments);
    }

    /**
     * The whole text with matching words marked (for titles).
     *
     * @return list<array{text: string, mark: bool}>
     */
    public static function marked(string $text, ?SearchQuery $query): array
    {
        $segments = [];
        foreach (self::tokens($text) as $token) {
            $segments[] = ['text' => $token['text'], 'mark' => $token['word'] && $query !== null && self::matches($token['text'], $query)];
        }

        return self::merge($segments);
    }

    /** Whether a word of the text matches any word of the query. */
    public static function matches(string $word, SearchQuery $query): bool
    {
        $last = array_key_last($query->words);
        foreach (SearchText::words($word) as $normalized) {
            $forms = SearchText::variants($normalized);
            foreach ($query->words as $i => $variants) {
                foreach ($variants as $variant) {
                    foreach ($forms as $form) {
                        if ($form === $variant || ($i === $last && $query->prefix && str_starts_with($form, $variant))) {
                            return true;
                        }
                    }
                }
            }
        }

        return false;
    }

    /**
     * Words (letters, digits and their marks) and what lies between them,
     * with runs of white space made one space.
     *
     * @return list<array{text: string, word: bool}>
     */
    private static function tokens(string $text): array
    {
        $parts = preg_split('/([\p{L}\p{N}\p{M}]+)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $tokens = [];
        foreach ($parts === false ? [] : $parts as $i => $part) {
            if ($part === '') {
                continue;
            }
            $word = $i % 2 === 1;
            $tokens[] = ['text' => $word ? $part : (preg_replace('/\s+/u', ' ', $part) ?? $part), 'word' => $word];
        }

        return $tokens;
    }

    /**
     * @param list<array{text: string, mark: bool}> $segments
     *
     * @return list<array{text: string, mark: bool}>
     */
    private static function merge(array $segments): array
    {
        $merged = [];
        $text = '';
        $mark = null;
        foreach ($segments as $segment) {
            if ($mark !== null && $mark !== $segment['mark']) {
                $merged[] = ['text' => $text, 'mark' => $mark];
                $text = '';
            }
            $text .= $segment['text'];
            $mark = $segment['mark'];
        }
        if ($mark !== null) {
            $merged[] = ['text' => $text, 'mark' => $mark];
        }

        return $merged;
    }
}
