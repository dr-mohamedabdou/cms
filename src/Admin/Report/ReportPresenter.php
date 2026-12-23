<?php

declare(strict_types=1);

namespace Cms\Admin\Report;

use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Report\ReportColumn;
use Cms\Contracts\Report\ReportFigure;
use Cms\Contracts\Report\ReportResult;
use Cms\Contracts\Report\ReportSeries;
use Cms\Contracts\Report\ReportTable;
use Cms\Contracts\Site\SiteContext;
use Cms\I18n\LocaleFormatter;
use Cms\I18n\LocaleFormatterFactory;

/**
 * Turns a report's result into display strings for the admin template
 * (ADR-036): formatted cells and figures, links, a page of each table and
 * the geometry of the bar chart.
 *
 * @internal
 */
final readonly class ReportPresenter
{
    public const int PER_PAGE = 50;
    public const int CHART_WIDTH = 640;
    public const int CHART_HEIGHT = 160;

    public function __construct(
        private TranslatorInterface $translator,
        private LocaleFormatterFactory $formatters,
        private SiteContext $site,
    ) {}

    /**
     * @param array<string, int> $pages table key => requested page (1-based)
     *
     * @return array{figures: list<array{label: string, value: string}>, chart: array<string, mixed>|null, tables: list<array<string, mixed>>}
     */
    public function present(ReportResult $result, string $locale, array $pages): array
    {
        $fmt = $this->formatters->for($locale, $this->site->timezone);

        return [
            'figures' => array_map(fn(ReportFigure $f): array => ['label' => $this->t($f->label, $locale), 'value' => $f->value === null ? '–' : $this->cell($f->type, '', $f->value, $fmt, $locale)], $result->figures),
            'chart' => $result->series === null ? null : $this->chart($result->series, $fmt, $locale),
            'tables' => array_map(fn(ReportTable $t): array => $this->table($t, $fmt, $locale, $pages[$t->key] ?? 1), $result->tables),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function table(ReportTable $table, LocaleFormatter $fmt, string $locale, int $page): array
    {
        $total = $table->rows->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $columns = array_values(array_filter($table->columns, static fn(ReportColumn $c): bool => !$c->hidden));
        $rows = [];
        foreach ($table->rows->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE) as $row) {
            $cells = [];
            foreach ($columns as $column) {
                $value = $row[$column->key] ?? null;
                $cells[] = [
                    'text' => $value === null || $value === '' ? '' : $this->cell($column->type, $column->prefix, $value, $fmt, $locale),
                    'href' => $column->href === null ? null : $this->href($column->href, $row),
                    'numeric' => in_array($column->type, [ReportColumn::NUMBER, ReportColumn::DURATION, ReportColumn::BYTES], true),
                ];
            }
            $rows[] = $cells;
        }

        return [
            'key' => $table->key,
            'title' => $this->t($table->title, $locale),
            'empty' => $this->t($table->empty, $locale),
            'columns' => array_map(fn(ReportColumn $c): array => ['label' => $this->t($c->label, $locale), 'numeric' => in_array($c->type, [ReportColumn::NUMBER, ReportColumn::DURATION, ReportColumn::BYTES], true)], $columns),
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'pages' => $pages,
        ];
    }

    /**
     * @param array<string, string|int|float|bool|null> $row
     */
    private function href(string $template, array $row): ?string
    {
        $missing = false;
        $path = (string) preg_replace_callback('/\{([a-z][a-z0-9_]*)\}/', static function (array $m) use ($row, &$missing): string {
            $value = $row[$m[1]] ?? null;
            if (!is_scalar($value) || (string) $value === '') {
                $missing = true;

                return '';
            }

            return rawurlencode((string) $value);
        }, $template);

        return $missing ? null : $path;
    }

    public function cell(string $type, string $prefix, string|int|float|bool $value, LocaleFormatter $fmt, string $locale): string
    {
        return match ($type) {
            ReportColumn::NUMBER => is_int($value) || is_float($value) ? $fmt->number($value, is_float($value) ? 1 : 0) : (string) $value,
            ReportColumn::DURATION => $this->duration((int) $value, $locale),
            ReportColumn::BYTES => $this->bytes((int) $value, $fmt, $locale),
            ReportColumn::DATETIME => $this->dateTime((string) $value, $fmt),
            ReportColumn::DATE => $this->date((string) $value, $fmt),
            ReportColumn::LABEL => $this->t($prefix . $value, $locale),
            default => is_bool($value) ? ($value ? '✓' : '') : (string) $value,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function chart(ReportSeries $series, LocaleFormatter $fmt, string $locale): array
    {
        $count = count($series->points);
        $max = 0;
        foreach ($series->points as [, $value]) {
            $max = max($max, $value);
        }
        $slot = $count > 0 ? self::CHART_WIDTH / $count : self::CHART_WIDTH;
        $rtl = in_array($locale, ['ar', 'he', 'fa', 'ur'], true);
        $bars = [];
        foreach ($series->points as $i => [$label, $value]) {
            $height = $max > 0 ? round($value / $max * self::CHART_HEIGHT, 2) : 0.0;
            $position = $rtl ? $count - 1 - $i : $i;
            $text = $this->cell($series->labelType, $series->prefix, $label, $fmt, $locale);
            $bars[] = [
                'x' => round($position * $slot + $slot * 0.1, 2),
                'y' => round(self::CHART_HEIGHT - $height, 2),
                'width' => round(max(1.0, $slot * 0.8), 2),
                'height' => $height,
                'title' => $text . ': ' . $fmt->number($value, is_float($value) ? 1 : 0),
            ];
        }
        $axis = [];
        if ($count > 0) {
            foreach (array_unique([0, intdiv($count - 1, 2), $count - 1]) as $i) {
                $position = $rtl ? $count - 1 - $i : $i;
                $axis[] = ['x' => round($position * $slot + $slot / 2, 2), 'text' => $this->cell($series->labelType, $series->prefix, $series->points[$i][0], $fmt, $locale)];
            }
        }

        return [
            'title' => $this->t($series->title, $locale),
            'width' => self::CHART_WIDTH,
            'height' => self::CHART_HEIGHT,
            'bars' => $bars,
            'axis' => $axis,
            'max' => $fmt->number($max),
        ];
    }

    private function date(string $value, LocaleFormatter $fmt): string
    {
        $zone = new \DateTimeZone($this->site->timezone);
        if (preg_match('/^\d{4}-\d{2}$/D', $value) === 1) {
            $month = \DateTimeImmutable::createFromFormat('!Y-m', $value, $zone);
            $text = $month === false ? false : \IntlDateFormatter::formatObject($month, 'LLLL y', $fmt->icuLocale);

            return is_string($text) ? $text : $value;
        }
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);

        return $day === false ? $value : $fmt->date($day);
    }

    private function dateTime(string $value, LocaleFormatter $fmt): string
    {
        try {
            return $fmt->dateTime(new \DateTimeImmutable($value, new \DateTimeZone('UTC')));
        } catch (\Exception) {
            return $value;
        }
    }

    private function duration(int $seconds, string $locale): string
    {
        $minutes = intdiv(max(0, $seconds), 60);
        if ($minutes < 60) {
            return $this->t('reports.duration.minutes', $locale, ['minutes' => $minutes]);
        }
        $hours = intdiv($minutes, 60);
        if ($hours < 48) {
            return $this->t('reports.duration.hours', $locale, ['hours' => $hours, 'minutes' => $minutes % 60]);
        }

        return $this->t('reports.duration.days', $locale, ['days' => intdiv($hours, 24), 'hours' => $hours % 24]);
    }

    private function bytes(int $bytes, LocaleFormatter $fmt, string $locale): string
    {
        foreach (['gb' => 1024 ** 3, 'mb' => 1024 ** 2, 'kb' => 1024] as $unit => $size) {
            if ($bytes >= $size) {
                return $this->t('reports.bytes.' . $unit, $locale, ['size' => $fmt->number($bytes / $size, 1)]);
            }
        }

        return $this->t('reports.bytes.b', $locale, ['size' => $fmt->number($bytes)]);
    }

    /**
     * @param array<string, string|int|float> $parameters
     */
    private function t(string $key, string $locale, array $parameters = []): string
    {
        return $this->translator->translate($key, $parameters, $locale);
    }
}
