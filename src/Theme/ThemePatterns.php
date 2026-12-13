<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Content\Pattern\BlockPattern;

/**
 * The active theme's block patterns (ADR-032, THEME_DEVELOPMENT.md): each
 * key in theme.json "patterns" has a file patterns/{key}.{language}.json, or
 * patterns/{key}.json for every language, holding {"blocks": [...]}. A file
 * that is missing, too large or not such JSON is left out; the pattern
 * library then checks the blocks as a save would.
 *
 * @internal
 */
final readonly class ThemePatterns
{
    public const int MAX_BYTES = 262_144;

    public function __construct(private ThemeRegistry $themes) {}

    /**
     * @return list<BlockPattern>
     */
    public function patterns(string $language): array
    {
        $chain = $this->themes->active();
        if ($chain === null || preg_match('/^[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*$/D', $language) !== 1) {
            return [];
        }
        $patterns = [];
        foreach ($chain->patterns() as $key => $pattern) {
            $blocks = self::read($pattern['path'] . '/patterns/' . $key . '.' . $language . '.json')
                ?? self::read($pattern['path'] . '/patterns/' . $key . '.json');
            if ($blocks === null) {
                continue;
            }
            $patterns[] = new BlockPattern(
                BlockPattern::SOURCE_THEME . ':' . $key,
                ThemeManifest::label($pattern['titles'], $language, $key),
                BlockPattern::SOURCE_THEME,
                $blocks,
            );
        }

        return $patterns;
    }

    /**
     * @return list<array<mixed>>|null
     */
    private static function read(string $file): ?array
    {
        if (!is_file($file) || is_link($file) || filesize($file) > self::MAX_BYTES) {
            return null;
        }
        $json = file_get_contents($file);
        $data = is_string($json) ? json_decode($json, true, 64) : null;
        $blocks = is_array($data) ? ($data['blocks'] ?? null) : null;
        if (!is_array($blocks) || !array_is_list($blocks)) {
            return null;
        }

        return array_values(array_filter($blocks, 'is_array'));
    }
}
