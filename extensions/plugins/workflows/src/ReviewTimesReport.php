<?php

declare(strict_types=1);

namespace CmsWorkflows;

use Cms\Contracts\Report\ReportColumn;
use Cms\Contracts\Report\ReportFigure;
use Cms\Contracts\Report\ReportFilter;
use Cms\Contracts\Report\ReportInterface;
use Cms\Contracts\Report\ReportQuery;
use Cms\Contracts\Report\ReportResult;
use Cms\Contracts\Report\ReportTable;
use Cms\Extension\Api\PluginContext;

/**
 * Review times (ADR-036): per plan and level, how many reviews started in a
 * period and how they ended, how long an approved level took (median and
 * 90th percentile), and the reminders and escalations sent; per plan, the
 * rounds started and how long an approved round took in all.
 *
 * @phpstan-import-type Round from Store
 */
final readonly class ReviewTimesReport implements ReportInterface
{
    public function __construct(private PluginContext $context) {}

    public function filters(): array
    {
        return [ReportFilter::PERIOD, ReportFilter::TYPE];
    }

    public function description(): string
    {
        return 'workflows.report.description';
    }

    public function run(ReportQuery $query): ReportResult
    {
        $store = new Store($this->context);
        $typeNames = [];
        foreach ($this->context->content()->types() as $type) {
            $typeNames[$type['key']] = $type['name'][$query->locale] ?? $type['name']['en'] ?? $type['key'];
        }
        $plans = [];
        foreach ($store->plans() as $plan) {
            $plans[$plan['uuid']] = $plan;
        }
        $levels = [];
        $rounds = [];
        foreach ($store->levelLog($query->from, $query->to) as $entry) {
            $round = $entry['round'];
            if ($query->type !== null && $round['type'] !== $query->type) {
                continue;
            }
            $key = $round['plan'] . '#' . $entry['level'];
            $levels[$key] ??= [
                'plan' => $this->planLabel($round, $plans[$round['plan']] ?? null, $typeNames, $query->locale),
                'level' => $entry['level'] + 1,
                'level_name' => $this->levelName($round, $entry['level'], $query->locale),
                'started' => 0, 'approved' => 0, 'rejected' => 0, 'restarted' => 0, 'open' => 0,
                'durations' => [], 'reminders' => 0, 'escalations' => 0,
            ];
            $levels[$key]['started']++;
            match ($entry['outcome']) {
                Store::APPROVED => $levels[$key]['approved']++,
                Store::REJECTED => $levels[$key]['rejected']++,
                Store::RESTARTED => $levels[$key]['restarted']++,
                Store::OPEN => $levels[$key]['open']++,
                default => null,
            };
            if ($entry['outcome'] === Store::APPROVED && $entry['ended_at'] !== null) {
                $levels[$key]['durations'][] = self::seconds($entry['started_at'], $entry['ended_at']);
            }
            $levels[$key]['reminders'] += $entry['reminders'];
            $levels[$key]['escalations'] += $entry['escalated'] ? 1 : 0;

            $created = Store::time($round['created_at']);
            if ($created >= $query->from && $created < $query->to) {
                $rounds[$round['id']] ??= ['round' => $round, 'finished' => null];
                if ($round['status'] === Store::APPROVED && $entry['outcome'] === Store::APPROVED && $entry['ended_at'] !== null) {
                    $rounds[$round['id']]['finished'] = max($rounds[$round['id']]['finished'] ?? '', $entry['ended_at']);
                }
            }
        }
        ksort($levels);

        $byPlan = [];
        $allDurations = [];
        foreach ($rounds as ['round' => $round, 'finished' => $finished]) {
            $key = $round['plan'];
            $byPlan[$key] ??= ['plan' => $this->planLabel($round, $plans[$key] ?? null, $typeNames, $query->locale), 'rounds' => 0, 'approved' => 0, 'rejected' => 0, 'open' => 0, 'durations' => []];
            $byPlan[$key]['rounds']++;
            match ($round['status']) {
                Store::APPROVED => $byPlan[$key]['approved']++,
                Store::REJECTED => $byPlan[$key]['rejected']++,
                Store::OPEN => $byPlan[$key]['open']++,
                default => null,
            };
            if ($finished !== null) {
                $seconds = self::seconds($round['created_at'], $finished);
                $byPlan[$key]['durations'][] = $seconds;
                $allDurations[] = $seconds;
            }
        }
        ksort($byPlan);

        $levelRows = array_map(static function (array $row): array {
            $durations = $row['durations'];
            unset($row['durations']);

            return $row + ['median' => self::percentile($durations, 0.5), 'p90' => self::percentile($durations, 0.9)];
        }, array_values($levels));
        $planRows = array_map(static function (array $row): array {
            $durations = $row['durations'];
            unset($row['durations']);

            return $row + ['median' => self::percentile($durations, 0.5), 'p90' => self::percentile($durations, 0.9)];
        }, array_values($byPlan));
        $duration = static fn(string $key, string $label): ReportColumn => new ReportColumn($key, $label, ReportColumn::DURATION);
        $number = static fn(string $key, string $label): ReportColumn => new ReportColumn($key, $label, ReportColumn::NUMBER);

        return new ReportResult(
            figures: [
                new ReportFigure('workflows.report.rounds', count($rounds)),
                new ReportFigure('workflows.report.approved', array_sum(array_column($planRows, 'approved'))),
                new ReportFigure('workflows.report.rejected', array_sum(array_column($planRows, 'rejected'))),
                new ReportFigure('workflows.report.median_round', self::percentile($allDurations, 0.5), ReportColumn::DURATION),
            ],
            tables: [
                new ReportTable('levels', 'workflows.report.by_level', [
                    new ReportColumn('plan', 'workflows.report.plan'),
                    $number('level', 'workflows.report.level'),
                    new ReportColumn('level_name', 'workflows.report.level_name'),
                    $number('started', 'workflows.report.started'),
                    $number('approved', 'workflows.report.approved'),
                    $number('rejected', 'workflows.report.rejected'),
                    $number('restarted', 'workflows.report.restarted'),
                    $number('open', 'workflows.report.open'),
                    $duration('median', 'workflows.report.median'),
                    $duration('p90', 'workflows.report.p90'),
                    $number('reminders', 'workflows.report.reminders'),
                    $number('escalations', 'workflows.report.escalations'),
                ], $levelRows),
                new ReportTable('plans', 'workflows.report.by_plan', [
                    new ReportColumn('plan', 'workflows.report.plan'),
                    $number('rounds', 'workflows.report.rounds'),
                    $number('approved', 'workflows.report.approved'),
                    $number('rejected', 'workflows.report.rejected'),
                    $number('open', 'workflows.report.open'),
                    $duration('median', 'workflows.report.median_round'),
                    $duration('p90', 'workflows.report.p90_round'),
                ], $planRows),
            ],
        );
    }

    /**
     * The value at a percentile by the nearest-rank method, or null with no values.
     *
     * @param list<int> $values
     */
    public static function percentile(array $values, float $percentile): ?int
    {
        if ($values === []) {
            return null;
        }
        sort($values);
        $rank = max(1, (int) ceil($percentile * count($values)));

        return $values[min(count($values), $rank) - 1];
    }

    private static function seconds(string $from, string $to): int
    {
        return max(0, Store::time($to)->getTimestamp() - Store::time($from)->getTimestamp());
    }

    /**
     * @param Round $round
     * @param array{type: string, section_title: ?string, language: ?string}|null $plan
     * @param array<string, string> $typeNames
     */
    private function planLabel(array $round, ?array $plan, array $typeNames, string $locale): string
    {
        $section = $plan['section_title'] ?? null;
        $type = $plan['type'] ?? $round['type'];

        return $this->context->translate('workflows.report.plan_label', [
            'type' => $typeNames[$type] ?? $type,
            'section' => $section ?? $this->context->translate('workflows.whole_type', [], $locale),
            'language' => ($plan === null ? null : $plan['language']) ?? $this->context->translate('workflows.all_languages', [], $locale),
        ], $locale);
    }

    /**
     * @param Round $round
     */
    private function levelName(array $round, int $level, string $locale): string
    {
        $name = $round['levels'][$level]['name'] ?? [];

        return $name[$locale] ?? $name['en'] ?? (reset($name) ?: '');
    }
}
