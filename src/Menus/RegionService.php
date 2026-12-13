<?php

declare(strict_types=1);

namespace Cms\Menus;

use Cms\Content\Block\BlockTreeNormalizer;
use Cms\Content\ContentAccess;
use Cms\Content\Html\HtmlBlockGuard;
use Cms\Content\Json;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\I18n\LanguageRepository;
use Cms\Media\MediaRepository;
use Cms\Media\MediaUsageTracker;
use Cms\Theme\FrontendChanged;
use Cms\Theme\ThemeRegistry;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * The blocks in a theme's regions (sidebars, footers), per theme, region
 * and language (`widgets.manage`, ADR-027). Each top-level block is one
 * row with its own audience; a region is saved as a whole.
 */
final readonly class RegionService
{
    public const string MEDIA_SUBJECT = 'region';
    public const int MAX_BLOCKS = 50;

    public function __construct(
        private Connection $db,
        private ThemeRegistry $themes,
        private LanguageRepository $languages,
        private BlockTreeNormalizer $normalizer,
        private MediaRepository $media,
        private AuthorizerInterface $authorizer,
        private ContentAccess $access,
        private AuditLoggerInterface $audit,
        private ClockInterface $clock,
        private EventDispatcherInterface $events,
        private HtmlBlockGuard $htmlGuard,
    ) {}

    /**
     * @return list<array{block: array<string, mixed>, audience: string}>
     */
    public function blocks(string $theme, string $region, string $language): array
    {
        $rows = $this->db->table('region_blocks')
            ->where('theme_slug', $theme)->where('region', $region)->where('language_code', $language)
            ->orderBy('sort')->orderBy('id')->get();
        $blocks = [];
        foreach ($rows as $row) {
            $block = Json::decodeArray($row['block']);
            $audience = is_string($row['audience']) && in_array($row['audience'], MenuItem::AUDIENCES, true) ? $row['audience'] : 'all';
            if ($block !== [] && !array_is_list($block)) {
                /** @var array<string, mixed> $block */
                $blocks[] = ['block' => $block, 'audience' => $audience];
            }
        }

        return $blocks;
    }

    /**
     * The blocks a visitor sees in a region.
     *
     * @return list<array<string, mixed>>
     */
    public function visible(string $theme, string $region, string $language, bool $signedIn): array
    {
        $visible = [];
        foreach ($this->blocks($theme, $region, $language) as $entry) {
            if ($entry['audience'] === 'all' || ($entry['audience'] === 'signed_in') === $signedIn) {
                $visible[] = $entry['block'];
            }
        }

        return $visible;
    }

    /**
     * @param mixed $blocks the block editor's list
     * @param mixed $audiences one audience per top-level block
     *
     * @throws ValidationException
     */
    public function save(string $theme, string $region, string $language, mixed $blocks, mixed $audiences, ?\DateTimeZone $timezone = null): void
    {
        $this->authorizer->authorize(MenuPermissions::WIDGETS);
        $chain = $this->themes->chain($theme) ?? throw ValidationException::single('theme', 'validation.theme.invalid');
        if (!array_key_exists($region, $chain->regions())) {
            throw ValidationException::single('region', 'validation.invalid');
        }
        if ($this->languages->find($language) === null) {
            throw ValidationException::single('language', 'validation.invalid');
        }
        try {
            $normalized = $this->normalizer->normalize($blocks, $language, $timezone ?? new \DateTimeZone('UTC'));
        } catch (ValidationException $e) {
            $errors = [];
            foreach ($e->errors as $path => $error) {
                $errors[$path === '' ? 'blocks' : 'blocks.' . $path] = $error;
            }
            throw new ValidationException($errors);
        }
        if (count($normalized) > self::MAX_BLOCKS) {
            throw ValidationException::single('blocks', 'validation.widgets.too_many');
        }
        $this->htmlGuard->assertAllowed(array_column($this->blocks($theme, $region, $language), 'block'), $normalized);
        $audiences = is_array($audiences) ? array_values($audiences) : [];
        $now = $this->clock->now();
        $this->db->transaction(function () use ($theme, $region, $language, $normalized, $audiences, $now): void {
            $this->db->table('region_blocks')->where('theme_slug', $theme)->where('region', $region)->where('language_code', $language)->delete();
            foreach ($normalized as $index => $block) {
                $audience = $audiences[$index] ?? 'all';
                $this->db->table('region_blocks')->insert([
                    'theme_slug' => $theme,
                    'region' => $region,
                    'language_code' => $language,
                    'block' => Json::encode($block),
                    'audience' => is_string($audience) && in_array($audience, MenuItem::AUDIENCES, true) ? $audience : 'all',
                    'sort' => $index,
                    'updated_by' => $this->access->currentUserId(),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }
            $this->media->replaceUsage(self::MEDIA_SUBJECT, self::subjectId($theme, $region, $language), 'blocks', $this->media->idsOf(MediaUsageTracker::uuidsIn($normalized)));
        });
        $this->audit->record('region.updated', 'region', $theme . '/' . $region . '/' . $language, ['blocks' => count($normalized)]);
        $this->events->dispatch(new FrontendChanged('regions'));
    }

    public static function subjectId(string $theme, string $region, string $language): int
    {
        return crc32($theme . '/' . $region . '/' . $language);
    }
}
