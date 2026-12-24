<?php

declare(strict_types=1);

namespace Cms\Seo\Sitemap;

use Cms\Content\Item\LiveCondition;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Site\SiteContext;
use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Events\FilterRegistry;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Routing\LanguageUrls;
use Cms\Routing\UrlGenerator;
use Psr\Clock\ClockInterface;

/**
 * Sitemaps per language with hreflang alternates (ADR-028). A language's
 * entries are its home page, the archives of routable types, then its
 * live, public, indexable items of routable types in id order, read in one
 * query per file with their canonical path joined. Each entry lists its
 * translations that are themselves listed, and x-default (the default
 * language), when there are at least two.
 */
final readonly class SitemapBuilder
{
    public const int PER_FILE = 1000;
    public const string NS = 'http://www.sitemaps.org/schemas/sitemap/0.9';
    public const string XHTML = 'http://www.w3.org/1999/xhtml';
    /** The plugin filter that adds entries (Cms\Extension\Api\Event\Filters::SITEMAP_ENTRIES). */
    public const string FILTER = 'sitemap.entries';
    /** The plugin filter that leaves items out (Cms\Extension\Api\Event\Filters::SITEMAP_EXCLUDE, ADR-041). */
    public const string EXCLUDE = 'sitemap.exclude';
    /** Items a plugin may leave out; more are ignored. */
    public const int MAX_EXCLUDED = 1000;

    public function __construct(
        private Connection $db,
        private LanguageUrls $languages,
        private UrlGenerator $urls,
        private ContentTypeRepository $types,
        private SiteContext $site,
        private ClockInterface $clock,
        private FilterRegistry $filters,
    ) {}

    /**
     * The sitemap files: language code => number of files.
     *
     * @return array<string, int>
     */
    public function files(): array
    {
        return $this->filesExcluding($this->excluded());
    }

    /**
     * @param list<string> $excluded item UUIDs as bytes
     *
     * @return array<string, int>
     */
    private function filesExcluding(array $excluded): array
    {
        $files = [];
        foreach (array_keys($this->languages->languages()) as $code) {
            $total = count($this->fixedEntries($code)) + $this->countItems($code, $excluded);
            $files[$code] = max(1, (int) ceil($total / self::PER_FILE));
        }

        return $files;
    }

    public function indexXml(): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="' . self::NS . '">' . "\n";
        foreach ($this->files() as $code => $count) {
            for ($n = 1; $n <= $count; $n++) {
                $xml .= '<sitemap><loc>' . self::e($this->site->url(self::filePath($code, $n))) . "</loc></sitemap>\n";
            }
        }

        return $xml . "</sitemapindex>\n";
    }

    /**
     * One sitemap file, or null when the language or page does not exist.
     */
    public function fileXml(string $language, int $page): ?string
    {
        $excluded = $this->excluded();
        $files = $this->filesExcluding($excluded);
        if (!isset($files[$language]) || $page < 1 || $page > $files[$language]) {
            return null;
        }
        $default = $this->languages->defaultLanguage();
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<urlset xmlns="' . self::NS . '" xmlns:xhtml="' . self::XHTML . '">' . "\n";
        foreach ($this->entriesExcluding($language, $page, $excluded) as $entry) {
            $xml .= '<url><loc>' . self::e($this->site->url($entry['path'])) . '</loc>';
            if ($entry['lastmod'] !== null) {
                $xml .= '<lastmod>' . $entry['lastmod']->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z') . '</lastmod>';
            }
            if (count($entry['alternates']) > 1) {
                foreach ($entry['alternates'] as $code => $path) {
                    $xml .= $this->link($code, $path);
                }
                if (isset($entry['alternates'][$default])) {
                    $xml .= $this->link('x-default', $entry['alternates'][$default]);
                }
            }
            $xml .= "</url>\n";
        }

        return $xml . "</urlset>\n";
    }

    public static function filePath(string $language, int $page): string
    {
        return '/sitemaps/' . rawurlencode($language) . '-' . $page . '.xml';
    }

    /**
     * @return list<array{path: string, lastmod: ?\DateTimeImmutable, alternates: array<string, string>}>
     */
    public function entries(string $language, int $page): array
    {
        return $this->entriesExcluding($language, $page, $this->excluded());
    }

    /**
     * Item UUIDs (as bytes) that plugins leave out of the sitemaps.
     *
     * @return list<string>
     */
    private function excluded(): array
    {
        if (!$this->filters->has(self::EXCLUDE)) {
            return [];
        }
        $value = $this->filters->apply(self::EXCLUDE, []);
        $excluded = [];
        foreach (is_array($value) ? $value : [] as $uuid) {
            if (is_string($uuid) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $uuid) === 1) {
                $excluded[strtolower($uuid)] = IdGenerator::uuidToBytes(strtolower($uuid));
            }
        }

        return array_slice(array_values($excluded), 0, self::MAX_EXCLUDED);
    }

    /**
     * @param list<string> $excluded
     *
     * @return list<array{path: string, lastmod: ?\DateTimeImmutable, alternates: array<string, string>}>
     */
    private function entriesExcluding(string $language, int $page, array $excluded): array
    {
        $fixed = $this->fixedEntries($language);
        $offset = ($page - 1) * self::PER_FILE;
        $entries = array_slice($fixed, $offset, self::PER_FILE);
        $itemOffset = max(0, $offset - count($fixed));
        $limit = self::PER_FILE - count($entries);
        if ($limit <= 0) {
            return $entries;
        }
        $rows = $this->itemRows($language, $limit, $itemOffset, $excluded);
        $groups = array_values(array_unique(array_map(static fn(array $r): string => $r['group'], $rows)));
        $alternates = $this->groupAlternates($groups, $excluded);
        foreach ($rows as $row) {
            $entries[] = ['path' => $row['url'], 'lastmod' => $row['lastmod'], 'alternates' => $alternates[$row['group']] ?? [$language => $row['url']]];
        }

        return $entries;
    }

    /**
     * The home page and the type archives of a language.
     *
     * @return list<array{path: string, lastmod: ?\DateTimeImmutable, alternates: array<string, string>}>
     */
    private function fixedEntries(string $language): array
    {
        $codes = array_keys($this->languages->languages());
        $homes = [];
        foreach ($codes as $code) {
            if ($this->homeListed($code)) {
                $homes[$code] = $this->urls->home($code);
            }
        }
        $entries = [];
        if (isset($homes[$language])) {
            $entries[] = ['path' => $homes[$language], 'lastmod' => null, 'alternates' => $homes];
        }
        foreach ($this->types->all() as $type) {
            $url = $this->urls->archive($type, $language);
            if ($url === null) {
                continue;
            }
            $archives = [];
            foreach ($codes as $code) {
                $archives[$code] = $this->urls->archive($type, $code) ?? '';
            }
            $entries[] = ['path' => $url, 'lastmod' => null, 'alternates' => array_filter($archives)];
        }

        return [...$entries, ...$this->extraEntries($language)];
    }

    /**
     * Entries that plugins add through the "sitemap.entries" filter (ADR-029):
     * a list of {path, lastmod?, alternates?} with site-relative paths. Anything
     * that is not a path of this site is dropped.
     *
     * @return list<array{path: string, lastmod: ?\DateTimeImmutable, alternates: array<string, string>}>
     */
    private function extraEntries(string $language): array
    {
        if (!$this->filters->has(self::FILTER)) {
            return [];
        }
        $value = $this->filters->apply(self::FILTER, [], $language);
        $entries = [];
        foreach (is_array($value) ? $value : [] as $entry) {
            if (!is_array($entry) || !is_string($entry['path'] ?? null) || !self::isSitePath($entry['path'])) {
                continue;
            }
            $lastmod = null;
            if (is_string($entry['lastmod'] ?? null)) {
                try {
                    $lastmod = new \DateTimeImmutable($entry['lastmod'], new \DateTimeZone('UTC'));
                } catch (\Exception) {
                    $lastmod = null;
                }
            }
            $alternates = [];
            foreach (is_array($entry['alternates'] ?? null) ? $entry['alternates'] : [] as $code => $path) {
                if (is_string($path) && self::isSitePath($path) && isset($this->languages->languages()[(string) $code])) {
                    $alternates[(string) $code] = $path;
                }
            }
            $entries[] = ['path' => $entry['path'], 'lastmod' => $lastmod, 'alternates' => $alternates === [] ? [$language => $entry['path']] : $alternates];
        }

        return $entries;
    }

    private static function isSitePath(string $path): bool
    {
        return preg_match('#^/(?![/\\\\])[^\s<>"]{0,2000}$#D', $path) === 1;
    }

    /** The home page is listed unless the language's front page is marked noindex. */
    private function homeListed(string $language): bool
    {
        $group = $this->urls->frontPageGroup();
        if ($group === '') {
            return true;
        }
        $row = $this->db->selectOne(
            'SELECT m.`noindex` FROM ' . $this->db->quoteTable('content_items') . ' i JOIN ' . $this->db->quoteTable('seo_meta')
            . " m ON m.`subject_type` = 'content' AND m.`subject_id` = i.`id` WHERE i.`translation_group_uuid` = ? AND i.`language_code` = ?",
            [IdGenerator::uuidToBytes($group), $language],
        );

        return $row === null || !Row::bool($row, 'noindex');
    }

    /**
     * @param list<string> $excluded
     */
    private function countItems(string $language, array $excluded): int
    {
        [$sql, $bindings] = $this->itemQuery([$language], $excluded);

        return Row::scalarInt($this->db->scalar('SELECT COUNT(*) ' . $sql, $bindings));
    }

    /**
     * @param list<string> $excluded
     *
     * @return list<array{group: string, url: string, lastmod: \DateTimeImmutable}>
     */
    private function itemRows(string $language, int $limit, int $offset, array $excluded): array
    {
        [$sql, $bindings] = $this->itemQuery([$language], $excluded);
        $rows = [];
        foreach ($this->db->select('SELECT i.`translation_group_uuid` AS grp, i.`language_code` AS lang, i.`updated_at`, p.`path` ' . $sql . ' ORDER BY i.`id` LIMIT ' . $limit . ' OFFSET ' . $offset, $bindings) as $row) {
            $rows[] = [
                'group' => IdGenerator::bytesToUuid(Row::string($row, 'grp')),
                'url' => $this->languages->withPrefix($language, LanguageUrls::encode(Row::string($row, 'path'))),
                'lastmod' => new \DateTimeImmutable(Row::string($row, 'updated_at'), new \DateTimeZone('UTC')),
            ];
        }

        return $rows;
    }

    /**
     * Listed translations of each group: group => language => URL.
     *
     * @param list<string> $groups
     * @param list<string> $excluded
     *
     * @return array<string, array<string, string>>
     */
    private function groupAlternates(array $groups, array $excluded): array
    {
        if ($groups === []) {
            return [];
        }
        [$sql, $bindings] = $this->itemQuery(array_keys($this->languages->languages()), $excluded);
        $sql .= ' AND i.`translation_group_uuid` IN (' . implode(', ', array_fill(0, count($groups), '?')) . ')';
        array_push($bindings, ...array_map(IdGenerator::uuidToBytes(...), $groups));
        $alternates = [];
        foreach ($this->db->select('SELECT i.`translation_group_uuid` AS grp, i.`language_code` AS lang, p.`path` ' . $sql, $bindings) as $row) {
            $code = Row::string($row, 'lang');
            $alternates[IdGenerator::bytesToUuid(Row::string($row, 'grp'))][$code] = $this->languages->withPrefix($code, LanguageUrls::encode(Row::string($row, 'path')));
        }
        // Keep the languages' configured order.
        $order = array_flip(array_keys($this->languages->languages()));
        foreach ($alternates as &$links) {
            uksort($links, static fn(string $a, string $b): int => ($order[$a] ?? 0) <=> ($order[$b] ?? 0));
        }

        return $alternates;
    }

    /**
     * FROM and WHERE for listed items in some languages: live, public, not
     * trashed, of a routable type, with a canonical path, not noindex and
     * not the front page (the home page stands for it).
     *
     * @param list<string> $languages
     * @param list<string> $excluded item UUIDs as bytes, left out (ADR-041)
     *
     * @return array{0: string, 1: list<mixed>}
     */
    private function itemQuery(array $languages, array $excluded = []): array
    {
        $sql = 'FROM ' . $this->db->quoteTable('content_items') . ' i'
            . ' JOIN ' . $this->db->quoteTable('content_types') . ' t ON t.`id` = i.`content_type_id` AND t.`is_routable` = 1'
            . ' JOIN ' . $this->db->quoteTable('url_paths') . " p ON p.`subject_type` = 'content' AND p.`subject_id` = i.`id` AND p.`is_canonical` = 1"
            . ' LEFT JOIN ' . $this->db->quoteTable('seo_meta') . " m ON m.`subject_type` = 'content' AND m.`subject_id` = i.`id`"
            . ' WHERE i.`language_code` IN (' . implode(', ', array_fill(0, count($languages), '?')) . ')'
            . " AND i.`deleted_at` IS NULL AND i.`visibility` = 'public' AND (m.`noindex` IS NULL OR m.`noindex` = 0)"
            . ' AND ' . LiveCondition::sql('i');
        $bindings = [...$languages, ...LiveCondition::bindings($this->clock)];
        $front = $this->urls->frontPageGroup();
        if ($front !== '') {
            $sql .= ' AND i.`translation_group_uuid` <> ?';
            $bindings[] = IdGenerator::uuidToBytes($front);
        }
        if ($excluded !== []) {
            $sql .= ' AND i.`uuid` NOT IN (' . implode(', ', array_fill(0, count($excluded), '?')) . ')';
            array_push($bindings, ...$excluded);
        }

        return [$sql, $bindings];
    }

    private function link(string $hreflang, string $path): string
    {
        return '<xhtml:link rel="alternate" hreflang="' . self::e($hreflang) . '" href="' . self::e($this->site->url($path)) . '"/>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1 | ENT_SUBSTITUTE, 'UTF-8');
    }
}
