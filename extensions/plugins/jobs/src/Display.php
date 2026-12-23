<?php

declare(strict_types=1);

namespace CmsJobs;

use Cms\Extension\Api\PluginContext;

/**
 * What visitors see: the jobs_openings() and jobs_details() Twig functions
 * behind the blocks, the closing date on list cards, and the details
 * placed on a vacancy's own page.
 */
final class Display
{
    public const int MAX_OPENINGS = 20;

    /**
     * jobs_openings(attrs, language): open vacancies, closing soonest first.
     *
     * @return array{jobs: list<array<string, mixed>>, text: array<string, string>}
     */
    public function openings(PluginContext $context, mixed $attrs = [], mixed $language = null): array
    {
        $attrs = is_array($attrs) ? $attrs : [];
        $language = self::language($context, $language);
        $count = $attrs['count'] ?? 5;
        $count = is_int($count) || is_float($count) ? max(1, min(self::MAX_OPENINGS, (int) $count)) : 5;
        $jobs = [];
        foreach ($context->content()->query(Schema::TYPE, $language, Schema::OPEN, 'closes', $count)['items'] as $item) {
            $job = JobView::from($item);
            $jobs[] = [
                'title' => $job->title,
                'url' => $context->site()->url($job->url),
                'meta' => self::parts($context, $job, $language),
            ];
        }

        return ['jobs' => $jobs, 'text' => [
            'empty' => $context->translate('jobs.openings.empty', [], $language),
            'label' => $context->translate('jobs.block.openings', [], $language),
        ]];
    }

    /**
     * jobs_details(uuid, language): a vacancy's terms and how to apply.
     *
     * @return array<string, mixed>|null
     */
    public function details(PluginContext $context, mixed $uuid = null, mixed $language = null): ?array
    {
        $item = is_string($uuid) && $uuid !== '' ? $context->content()->find($uuid) : null;
        if ($item === null || ($item['type'] ?? null) !== Schema::TYPE) {
            return null;
        }
        $job = JobView::from($item);
        $language = self::language($context, $language ?? $job->language);
        $t = static fn(string $key): string => $context->translate($key, [], $language);
        $rows = [];
        if ($job->employment !== '') {
            $rows[] = [$t('jobs.details.type'), $t('jobs.employment.' . $job->employment)];
        }
        if ($job->location !== '' || $job->remote) {
            $rows[] = [$t('jobs.details.location'), implode(' · ', array_filter([$job->location, $job->remote ? $t('jobs.remote') : '']))];
        }
        if ($job->salary !== '') {
            $rows[] = [$t('jobs.details.salary'), $job->salary];
        }
        if ($job->reference !== '') {
            $rows[] = [$t('jobs.details.reference'), $job->reference];
        }
        $open = $job->open($context->clock()->now());

        return [
            'id' => 'job-details-' . substr($job->uuid, 0, 8),
            'open' => $open,
            'closes' => $job->closes === null ? null : ['text' => $context->formatDate($job->closes, $language, 'long', 'short'), 'datetime' => self::iso($context, $job->closes)],
            'rows' => array_map(static fn(array $row): array => ['label' => $row[0], 'value' => $row[1]], $rows),
            'apply' => $open && $job->apply !== null ? [
                'url' => str_starts_with($job->apply['url'], '/') ? $context->site()->url($job->apply['url']) : $job->apply['url'],
                'text' => $job->apply['text'] !== '' ? $job->apply['text'] : $t('jobs.apply'),
            ] : null,
            'text' => [
                'heading' => $t('jobs.details.heading'),
                'closes' => $t('jobs.details.closes'),
                'open_ended' => $t('jobs.details.open_ended'),
                'closed' => $t('jobs.status.closed'),
            ],
        ];
    }

    /**
     * Filter content.render.blocks: on a vacancy's page, its details block
     * is told which vacancy it shows; when the body has none, one is placed
     * first.
     *
     * @param array<mixed> $blocks
     * @param array{uuid: string, type: string, language: string}|null $item
     *
     * @return array<mixed>
     */
    public function blocks(array $blocks, PluginContext $context, string $language, ?array $item = null): array
    {
        if ($item === null || $item['type'] !== Schema::TYPE) {
            return $blocks;
        }
        $found = false;
        foreach ($blocks as $i => $block) {
            if (is_array($block) && ($block['type'] ?? null) === Blocks\DetailsBlock::NAME) {
                $block['attrs'] = ['job' => $item['uuid']];
                $blocks[$i] = $block;
                $found = true;
            }
        }
        if (!$found) {
            array_unshift($blocks, ['type' => Blocks\DetailsBlock::NAME, 'v' => 1, 'attrs' => ['job' => $item['uuid']], 'children' => []]);
        }

        return $blocks;
    }

    /**
     * Hook theme.card_meta: a vacancy's closing date, type and place in
     * place of the publication date on list cards.
     *
     * @param array<string, mixed> $vars
     */
    public function card(array $vars, PluginContext $context): string
    {
        $item = is_array($vars['item'] ?? null) ? $vars['item'] : [];
        if (($item['type'] ?? null) !== Schema::TYPE) {
            return '';
        }
        $meta = self::meta($context, JobView::from($item), self::language($context, $vars['language'] ?? null));
        if ($meta === '') {
            return '';
        }

        return '<p class="card-subtitle text-body-secondary small mb-2 jobs-card-meta">' . $meta . '</p>';
    }

    /**
     * The closing date, type and place: text, with a machine-readable time
     * for the date.
     *
     * @return list<array{text: string, datetime: string|null}>
     */
    private static function parts(PluginContext $context, JobView $job, string $language): array
    {
        $parts = [];
        if ($job->closes !== null) {
            $key = $job->open($context->clock()->now()) ? 'jobs.card.closes' : 'jobs.card.closed';
            $parts[] = ['text' => $context->translate($key, [], $language) . ' ' . $context->formatDate($job->closes, $language, 'medium'), 'datetime' => self::iso($context, $job->closes)];
        }
        if ($job->employment !== '') {
            $parts[] = ['text' => $context->translate('jobs.employment.' . $job->employment, [], $language), 'datetime' => null];
        }
        if ($job->location !== '') {
            $parts[] = ['text' => $job->location, 'datetime' => null];
        }

        return $parts;
    }

    /** The parts as escaped HTML, for the card hook. */
    private static function meta(PluginContext $context, JobView $job, string $language): string
    {
        $e = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $html = [];
        foreach (self::parts($context, $job, $language) as $part) {
            $html[] = $part['datetime'] === null ? $e($part['text']) : '<time datetime="' . $e($part['datetime']) . '">' . $e($part['text']) . '</time>';
        }

        return implode('<span aria-hidden="true"> · </span><span class="visually-hidden">, </span>', $html);
    }

    private static function iso(PluginContext $context, \DateTimeImmutable $value): string
    {
        return $value->setTimezone(new \DateTimeZone($context->site()->timezone))->format('Y-m-d\TH:i:sP');
    }

    public static function language(PluginContext $context, mixed $language): string
    {
        $site = $context->site();

        return is_string($language) && in_array($language, $site->languages, true) ? $language : $site->defaultLanguage;
    }
}
