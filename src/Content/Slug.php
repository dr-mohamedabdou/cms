<?php

declare(strict_types=1);

namespace Cms\Content;

/**
 * URL slugs. Letters of any script are kept (Arabic slugs are allowed), as
 * are digits and combining marks; everything else becomes a hyphen.
 */
final class Slug
{
    public const int MAX_LENGTH = 191;
    public const string PATTERN = '/^[\p{Ll}\p{Lo}\p{Lm}\p{M}\p{N}]+(?:-[\p{Ll}\p{Lo}\p{Lm}\p{M}\p{N}]+)*$/Du';

    private function __construct() {}

    public static function fromText(string $text): string
    {
        $text = \Normalizer::normalize($text, \Normalizer::FORM_C);
        $slug = mb_strtolower(is_string($text) ? $text : '');
        // Arabic tatweel and Arabic-Indic digits are normalized; other characters outside letters, marks and digits become hyphens.
        $slug = strtr($slug, ['ـ' => '', '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        $slug = (string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', '-', $slug);
        $slug = trim($slug, '-');

        return rtrim(mb_substr($slug, 0, self::MAX_LENGTH - 8), '-');
    }

    public static function isValid(string $slug): bool
    {
        return mb_strlen($slug) <= self::MAX_LENGTH && preg_match(self::PATTERN, $slug) === 1;
    }
}
