<?php

declare(strict_types=1);

namespace CmsGovernment;

use Cms\Contracts\Report\ReportColumn;
use Cms\Contracts\Report\ReportFigure;
use Cms\Contracts\Report\ReportFilter;
use Cms\Contracts\Report\ReportInterface;
use Cms\Contracts\Report\ReportQuery;
use Cms\Contracts\Report\ReportResult;
use Cms\Contracts\Report\ReportTable;
use Cms\Extension\Api\PluginContext;

/**
 * Service feedback (ADR-042): for a period, each page's "Was this page
 * helpful?" answers, the share that said yes and the reasons given after a
 * no, the pages with the most noes first. Counted in the database from one
 * index; titles come from the module's own page list.
 */
final readonly class FeedbackReport implements ReportInterface
{
    /** Page ids looked up per query. */
    private const int CHUNK = 500;

    public function __construct(private PluginContext $context) {}

    public function filters(): array
    {
        return [ReportFilter::PERIOD, ReportFilter::LANGUAGE];
    }

    public function description(): string
    {
        return 'government.report.description';
    }

    public function run(ReportQuery $query): ReportResult
    {
        $db = $this->context->database();
        $counts = $db->table('answers')->where('created_at', '>=', $query->from)->where('created_at', '<', $query->to)->countBy('page_id', 'outcome');
        $byPage = [];
        foreach ($counts as $row) {
            $id = is_numeric($row['page_id'] ?? null) ? (int) $row['page_id'] : 0;
            $byPage[$id][] = $row;
        }
        $pages = [];
        foreach (array_chunk(array_keys($byPage), self::CHUNK) as $ids) {
            foreach ($db->table('pages')->select('id', 'item', 'type', 'language', 'title')->whereIn('id', $ids)->get() as $page) {
                $pages[is_numeric($page['id'] ?? null) ? (int) $page['id'] : 0] = $page;
            }
        }

        $reasons = array_flip(array_intersect_key(FeedbackStore::OUTCOMES, array_flip(FeedbackStore::REASONS)));
        $rows = [];
        $totals = ['answers' => 0, 'yes' => 0, 'no' => 0];
        foreach ($byPage as $id => $groups) {
            $page = $pages[$id] ?? null;
            if ($page === null || ($query->language !== null && $page['language'] !== $query->language)) {
                continue;
            }
            $row = [
                'title' => $query->contentTitles ? (is_string($page['title']) ? $page['title'] : '') : (is_string($page['item']) ? $page['item'] : ''),
                'language' => is_string($page['language']) ? $page['language'] : '',
                'answers' => 0,
                'yes' => 0,
                'no' => 0,
                'helpful' => null,
            ];
            foreach (FeedbackStore::REASONS as $reason) {
                $row[$reason] = 0;
            }
            foreach ($groups as $group) {
                $count = is_int($group['count']) ? $group['count'] : 0;
                $outcome = is_numeric($group['outcome']) ? (int) $group['outcome'] : -1;
                $row['answers'] += $count;
                if ($outcome === FeedbackStore::OUTCOMES[FeedbackStore::YES]) {
                    $row['yes'] += $count;
                } elseif ($outcome >= FeedbackStore::OUTCOMES[FeedbackStore::NO]) {
                    $row['no'] += $count;
                    $reason = $reasons[$outcome] ?? null;
                    if ($reason !== null) {
                        $row[$reason] += $count;
                    }
                }
            }
            $row['helpful'] = $row['answers'] > 0 ? round(100 * $row['yes'] / $row['answers'], 1) : null;
            $row['type'] = is_string($page['type']) ? $page['type'] : '';
            $row['uuid'] = is_string($page['item']) ? $page['item'] : '';
            foreach (['answers', 'yes', 'no'] as $key) {
                $totals[$key] += $row[$key];
            }
            $rows[] = $row;
        }
        usort($rows, static fn(array $a, array $b): int => [$b['no'], $b['answers'], $a['title']] <=> [$a['no'], $a['answers'], $b['title']]);

        $number = static fn(string $key, string $label): ReportColumn => new ReportColumn($key, $label, ReportColumn::NUMBER);
        $columns = [
            new ReportColumn('title', 'government.report.page', href: $query->contentTitles ? '/admin/content/{type}/{uuid}' : null),
            new ReportColumn('language', 'government.report.language'),
            $number('answers', 'government.report.answers'),
            $number('yes', 'government.report.yes'),
            $number('no', 'government.report.no'),
            $number('helpful', 'government.report.helpful'),
        ];
        foreach (FeedbackStore::REASONS as $reason) {
            $columns[] = $number($reason, 'government.reason.' . $reason);
        }
        $columns[] = new ReportColumn('type', 'government.report.type', hidden: true);
        $columns[] = new ReportColumn('uuid', 'government.report.uuid', hidden: true);

        return new ReportResult(
            figures: [
                new ReportFigure('government.report.answers', $totals['answers']),
                new ReportFigure('government.report.yes', $totals['yes']),
                new ReportFigure('government.report.no', $totals['no']),
                new ReportFigure('government.report.helpful', $totals['answers'] > 0 ? round(100 * $totals['yes'] / $totals['answers'], 1) : null),
            ],
            tables: [
                new ReportTable('pages', 'government.report.by_page', $columns, $rows, 'government.report.empty'),
            ],
        );
    }
}
