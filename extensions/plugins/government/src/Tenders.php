<?php

declare(strict_types=1);

namespace CmsGovernment;

use Cms\Extension\Api\PluginContext;

/**
 * The government_tenders() Twig function behind the government/tenders block
 * (ADR-042): open tenders, those closing soonest first, or closed ones, the
 * latest to close first, and paged.
 */
final class Tenders
{
    public const string PAGE = 'tenders_page';

    /**
     * government_tenders(attrs, language).
     *
     * @return array<string, mixed>
     */
    public function tenders(PluginContext $context, mixed $attrs = [], mixed $language = null): array
    {
        $attrs = is_array($attrs) ? $attrs : [];
        $language = Display::language($context, $language);
        $visitor = $context->visitor();
        $count = Finder::count($attrs['count'] ?? null);
        $closed = ($attrs['show'] ?? null) === 'closed';
        $t = new Texts($context, $language);
        $page = ctype_digit($visitor->query(self::PAGE)) ? max(1, (int) $visitor->query(self::PAGE)) : 1;
        $result = $context->content()->query(Schema::TENDER, $language, $closed ? Schema::CLOSED : Schema::OPEN, $closed ? '-closes' : 'closes', $count, ($page - 1) * $count);
        $now = $context->clock()->now();
        $tenders = [];
        foreach ($result['items'] as $item) {
            $tender = TenderView::from($item);
            $status = $tender->status($now);
            $tenders[] = [
                'title' => $tender->title,
                'url' => Display::url($context, $tender->url),
                'excerpt' => $tender->excerpt,
                'reference' => $tender->reference,
                'closes' => Display::time($context, $tender->closes, $language),
                'status' => $status,
                'state' => $t('government.tender.' . $status),
            ];
        }
        $path = $visitor->path();
        $action = $visitor->url($path === '' ? '/' : $path);
        $link = static fn(int $to): string => $action . ($to > 1 ? '?' . http_build_query([self::PAGE => (string) $to], '', '&', PHP_QUERY_RFC3986) : '');
        $pages = max(1, (int) ceil($result['total'] / $count));

        return [
            'id' => 'government-tenders-' . ($closed ? 'closed' : 'open'),
            'tenders' => $tenders,
            'closed' => $closed,
            'pages' => $pages,
            'page' => min($page, $pages),
            'previous' => $page > 1 ? $link($page - 1) : null,
            'next' => $page < $pages ? $link($page + 1) : null,
            'text' => [
                'list' => $t($closed ? 'government.tenders.closed' : 'government.tenders.open'),
                'empty' => $t($closed ? 'government.tenders.none_closed' : 'government.tenders.none_open'),
                'reference' => $t('government.tender.reference'),
                'closes' => $t('government.tender.closes'),
                'closed_on' => $t('government.tender.closed_on'),
                'status' => $t('government.tender.status'),
                'pages' => $t('government.pages'),
                'previous' => $t('government.previous'),
                'next' => $t('government.next'),
                'page' => $t('government.page', ['page' => min($page, $pages), 'pages' => $pages]),
            ],
        ];
    }
}
