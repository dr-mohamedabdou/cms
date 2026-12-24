<?php

declare(strict_types=1);

namespace CmsAdvancedSeo;

use Cms\Extension\Api\PluginContext;

/**
 * What the audit finds on one live page (ADR-041), from the item as visitors
 * see it: its printed title and description, headings, images, links, the
 * length of its text and its translations.
 *
 * @phpstan-type Finding array{kind: string, severity: string, detail: string}
 * @phpstan-type Link array{target_item: ?string, path_hash: string}
 * @phpstan-type Result array{title: string, description: string, findings: list<Finding>, links: list<Link>}
 */
final class Checks
{
    public const string PROBLEM = 'problem';
    public const string INFORMATION = 'information';

    public const int TITLE_MIN = 10;
    public const int TITLE_MAX = 60;
    public const int DESCRIPTION_MIN = 50;
    public const int DESCRIPTION_MAX = 160;
    public const int THIN_WORDS = 50;
    /** Links checked per page; the rest are not looked at. */
    public const int MAX_LINKS = 100;
    public const int MAX_IMAGES = 100;

    /** Finding kinds by severity, in the report's order. */
    public const array KINDS = [
        'title_long' => self::PROBLEM,
        'title_short' => self::PROBLEM,
        'duplicate_title' => self::PROBLEM,
        'description_missing' => self::PROBLEM,
        'description_short' => self::PROBLEM,
        'description_long' => self::PROBLEM,
        'duplicate_description' => self::PROBLEM,
        'heading_h1' => self::PROBLEM,
        'heading_skip' => self::PROBLEM,
        'image_alt' => self::PROBLEM,
        'media_missing' => self::PROBLEM,
        'link_unavailable' => self::PROBLEM,
        'link_missing' => self::PROBLEM,
        'link_gone' => self::PROBLEM,
        'canonical_unavailable' => self::PROBLEM,
        'link_redirect' => self::INFORMATION,
        'noindex' => self::INFORMATION,
        'thin_content' => self::INFORMATION,
        'no_translation' => self::INFORMATION,
    ];

    /** Attributes that hold addresses, media or settings rather than text. */
    private const array NOT_TEXT = ['url', 'link', 'image', 'file', 'images', 'level', 'style', 'size', 'columns', 'ordered', 'header', 'html', 'id', 'anchor', 'item', 'category', 'count'];
    private const string MARKUP_LINK = '/\[([^\[\]\n]{1,500})\]\(([^()\s]{1,2048})\)/u';

    /** @var list<string> */
    private array $text = [];
    /** @var list<int> */
    private array $headings = [];
    /** @var list<string> */
    private array $paths = [];
    /** @var list<string> */
    private array $media = [];

    public function __construct(private readonly PluginContext $context) {}

    /**
     * @param array<string, mixed> $item an item in the representation of ContentAccess::live()
     *
     * @return Result
     */
    public function check(array $item): array
    {
        $this->text = [];
        $this->headings = [];
        $this->paths = [];
        $this->media = [];
        $language = self::string($item, 'language');
        $seo = is_array($item['seo'] ?? null) ? $item['seo'] : [];
        $findings = [];

        $title = self::string($seo, 'title') !== '' ? self::string($seo, 'title') : self::string($item, 'title');
        $length = mb_strlen($title);
        if ($length > self::TITLE_MAX) {
            $findings[] = self::finding('title_long', (string) $length);
        } elseif ($length < self::TITLE_MIN) {
            $findings[] = self::finding('title_short', (string) $length);
        }
        $description = self::string($seo, 'description') !== '' ? self::string($seo, 'description') : self::plain(self::string($item, 'excerpt'));
        $description = trim((string) preg_replace('/\s+/u', ' ', $description));
        $length = mb_strlen($description);
        if ($length === 0) {
            $findings[] = self::finding('description_missing');
        } elseif ($length < self::DESCRIPTION_MIN) {
            $findings[] = self::finding('description_short', (string) $length);
        } elseif ($length > self::DESCRIPTION_MAX) {
            $findings[] = self::finding('description_long', (string) $length);
        }
        if (($seo['noindex'] ?? false) === true) {
            $findings[] = self::finding('noindex');
        }

        $this->walk(is_array($item['blocks'] ?? null) ? $item['blocks'] : []);
        array_push($findings, ...$this->headingFindings());
        array_push($findings, ...$this->mediaFindings($language));
        [$linkFindings, $links] = $this->linkFindings(self::string($item, 'path'));
        array_push($findings, ...$linkFindings);

        $words = preg_match_all('/[\p{L}\p{N}]+/u', implode(' ', $this->text));
        if ($words < self::THIN_WORDS) {
            $findings[] = self::finding('thin_content', (string) $words);
        }
        $translations = $item['translations'] ?? [];
        $translated = is_object($translations) ? get_object_vars($translations) : (is_array($translations) ? $translations : []);
        if (count($this->context->site()->languages) > 1 && $translated === []) {
            $findings[] = self::finding('no_translation');
        }

        return ['title' => $title, 'description' => $description, 'findings' => $findings, 'links' => $links];
    }

    /**
     * A site path as the audit compares paths: decoded, without the query,
     * fragment or trailing slash.
     */
    public static function pathHash(string $path): string
    {
        $path = rawurldecode((string) preg_replace('/[?#].*$/sD', '', trim($path)));
        $path = $path === '/' ? '/' : rtrim($path, '/');

        return hash('sha256', $path === '' ? '/' : $path);
    }

    /**
     * @return Finding
     */
    public static function finding(string $kind, string $detail = ''): array
    {
        return ['kind' => $kind, 'severity' => self::KINDS[$kind] ?? self::INFORMATION, 'detail' => mb_substr($detail, 0, 500)];
    }

    /**
     * Inline markup as plain text: link texts kept, emphasis and escapes removed.
     */
    public static function plain(string $text): string
    {
        $text = (string) preg_replace(self::MARKUP_LINK, '$1', $text);
        $text = (string) preg_replace('/\\\\([*\[\]\\\\])/u', '$1', str_replace('**', '', $text));

        return str_replace('*', '', $text);
    }

    /**
     * @param array<mixed> $blocks
     */
    private function walk(array $blocks): void
    {
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            $type = is_string($block['type'] ?? null) ? $block['type'] : '';
            $attrs = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
            if ($type === 'heading') {
                $level = $attrs['level'] ?? null;
                if (is_string($level) || is_int($level)) {
                    $this->headings[] = max(1, min(6, (int) $level));
                }
            }
            if ($type === 'html' && is_string($attrs['html'] ?? null)) {
                $this->html($attrs['html']);
            }
            foreach (['image', 'file'] as $key) {
                if (is_string($attrs[$key] ?? null) && $attrs[$key] !== '') {
                    $this->media[] = $attrs[$key];
                }
            }
            if (is_array($attrs['images'] ?? null)) {
                foreach ($attrs['images'] as $uuid) {
                    if (is_string($uuid) && $uuid !== '') {
                        $this->media[] = $uuid;
                    }
                }
            }
            foreach (['url', 'link'] as $key) {
                if (is_string($attrs[$key] ?? null)) {
                    $this->path($attrs[$key]);
                }
            }
            foreach ($attrs as $key => $value) {
                if (is_string($value) && !in_array($key, self::NOT_TEXT, true)) {
                    $this->markup($value);
                }
            }
            if (is_array($block['children'] ?? null)) {
                $this->walk($block['children']);
            }
        }
    }

    private function markup(string $value): void
    {
        if (preg_match_all(self::MARKUP_LINK, $value, $matches) > 0) {
            foreach ($matches[2] as $target) {
                $this->path($target);
            }
        }
        $this->text[] = self::plain($value);
    }

    private function html(string $html): void
    {
        if (preg_match_all('/<h([1-6])\b/i', $html, $matches) > 0) {
            foreach ($matches[1] as $level) {
                $this->headings[] = (int) $level;
            }
        }
        if (preg_match_all('/\bhref\s*=\s*["\']([^"\']*)["\']/i', $html, $matches) > 0) {
            foreach ($matches[1] as $target) {
                $this->path(html_entity_decode($target, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
        }
        $this->text[] = html_entity_decode(strip_tags((string) preg_replace('/<(script|style)\b.*?<\/\1>/is', ' ', $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /** A site path (not "//host"); other targets (other sites, mail, fragments) are not checked. */
    private function path(string $target): void
    {
        $target = trim($target);
        if (str_starts_with($target, '/') && !str_starts_with($target, '//') && !in_array($target, $this->paths, true)) {
            $this->paths[] = $target;
        }
    }

    /**
     * The title is the page's only h1; the body's headings start at h2 and
     * go down one level at a time.
     *
     * @return list<Finding>
     */
    private function headingFindings(): array
    {
        $findings = [];
        $previous = 1;
        $h1 = false;
        $skip = null;
        foreach ($this->headings as $level) {
            if ($level === 1) {
                $h1 = true;
            } elseif ($level > $previous + 1 && $skip === null) {
                $skip = 'h' . $previous . ' → h' . $level;
            }
            $previous = $level;
        }
        if ($h1) {
            $findings[] = self::finding('heading_h1');
        }
        if ($skip !== null) {
            $findings[] = self::finding('heading_skip', $skip);
        }

        return $findings;
    }

    /**
     * @return list<Finding>
     */
    private function mediaFindings(string $language): array
    {
        $findings = [];
        $seen = [];
        foreach (array_slice($this->media, 0, self::MAX_IMAGES) as $uuid) {
            if (isset($seen[$uuid])) {
                continue;
            }
            $seen[$uuid] = true;
            $media = $this->context->media()->find($uuid, $language);
            if ($media === null) {
                $findings[] = self::finding('media_missing', $uuid);
            } elseif ($media['kind'] === 'image' && trim($media['alt']) === '') {
                $findings[] = self::finding('image_alt', $media['title'] !== '' ? $media['title'] : $uuid);
            }
        }

        return $findings;
    }

    /**
     * @return array{0: list<Finding>, 1: list<Link>}
     */
    private function linkFindings(string $ownPath): array
    {
        $findings = [];
        $links = [];
        $own = $ownPath === '' ? null : self::pathHash($ownPath);
        foreach (array_slice($this->paths, 0, self::MAX_LINKS) as $path) {
            $hash = self::pathHash($path);
            if ($hash === $own) {
                continue;
            }
            $resolved = $this->context->content()->resolvePath($path);
            $links[] = ['target_item' => $resolved['item'], 'path_hash' => $hash];
            match ($resolved['status']) {
                'unavailable' => $findings[] = self::finding('link_unavailable', $path),
                'missing' => $findings[] = self::finding('link_missing', $path),
                'gone' => $findings[] = self::finding('link_gone', $path),
                'redirect' => $findings[] = self::finding('link_redirect', $path . ' → ' . ($resolved['target'] ?? '')),
                default => null,
            };
        }

        return [$findings, $links];
    }

    /**
     * @param array<mixed> $values
     */
    private static function string(array $values, string $key): string
    {
        return is_string($values[$key] ?? null) ? $values[$key] : '';
    }
}
