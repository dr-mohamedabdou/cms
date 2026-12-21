<?php

declare(strict_types=1);

namespace Cms\Search\Text;

/**
 * The text pipeline shared by indexing and queries (ADR-034). Both sides
 * go through the same steps, so a visitor's spelling variant meets the
 * stored word: Unicode NFKC, case folding, accents and Arabic diacritics
 * removed, Arabic letter variants unified, Eastern digits made ASCII.
 * tests/Fixtures/search/normalization-corpus.json is the specification.
 *
 * @internal
 */
final class SearchText
{
    /** Longest stored word, in characters (the column is 64 characters wide). */
    public const int MAX_WORD = 64;

    /** Prefixes the light stemmer removes, longest first. */
    private const array PREFIXES = ['وال', 'بال', 'كال', 'فال', 'لل', 'ال'];

    private const array SEATS = ['ؤ' => 'ء', 'ئ' => 'ء'];

    private const array LETTERS = [
        'ٱ' => 'ا', // alef wasla (has no decomposition)
        'ى' => 'ي', // alef maqsura
        'ة' => 'ه', // taa marbuta
        'ک' => 'ك', // Persian kaf
        'ی' => 'ي', // Persian yeh
        'ـ' => '',  // tatweel
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
        '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
        '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    private function __construct() {}

    /**
     * The text folded for matching: lower case, no accents or diacritics,
     * one form per Arabic letter, ASCII digits.
     */
    public static function normalize(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        // NFKC first, so presentation forms (ﻻ, ﺍ) become ordinary letters;
        // then NFD separates hamza, madda, harakat and accents as marks.
        $text = \Normalizer::normalize($text, \Normalizer::FORM_KC);
        // Hamza on a waw or yeh seat is written either way (مسؤول, مسئول):
        // both become a bare hamza before the marks are removed.
        $text = strtr(is_string($text) ? $text : '', self::SEATS);
        $text = \Normalizer::normalize($text, \Normalizer::FORM_D);
        $text = (string) preg_replace('/\p{Mn}+/u', '', is_string($text) ? $text : '');
        $text = \Normalizer::normalize($text, \Normalizer::FORM_C);

        return strtr(mb_convert_case(is_string($text) ? $text : '', MB_CASE_FOLD, 'UTF-8'), self::LETTERS);
    }

    /**
     * The normalised words of a text: runs of letters and digits, each cut
     * to MAX_WORD characters.
     *
     * @return list<string>
     */
    public static function words(string $text): array
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', self::normalize($text), -1, PREG_SPLIT_NO_EMPTY);

        return array_map(static fn(string $word): string => mb_substr($word, 0, self::MAX_WORD), $words === false ? [] : $words);
    }

    /**
     * A normalised Arabic word without its definite-article prefix, or null
     * when it has none (or too little would remain).
     */
    public static function stem(string $word): ?string
    {
        foreach (self::PREFIXES as $prefix) {
            if (str_starts_with($word, $prefix) && mb_strlen($word) - mb_strlen($prefix) >= 2) {
                return mb_substr($word, mb_strlen($prefix));
            }
        }

        return null;
    }

    /**
     * Everything a text is found by: each word, and its stem where it has
     * one. Repeats are kept, so callers can count them.
     *
     * @return list<string>
     */
    public static function terms(string $text): array
    {
        $terms = [];
        foreach (self::words($text) as $word) {
            $terms[] = $word;
            $stem = self::stem($word);
            if ($stem !== null) {
                $terms[] = $stem;
            }
        }

        return $terms;
    }

    /**
     * The forms one query word may match: the word itself and its stem.
     *
     * @return list<string>
     */
    public static function variants(string $word): array
    {
        $stem = self::stem($word);

        return $stem === null ? [$word] : [$word, $stem];
    }
}
