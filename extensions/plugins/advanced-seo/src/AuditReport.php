<?php

declare(strict_types=1);

namespace CmsAdvancedSeo;

use Cms\Contracts\Report\ReportColumn;
use Cms\Contracts\Report\ReportFigure;
use Cms\Contracts\Report\ReportFilter;
use Cms\Contracts\Report\ReportInterface;
use Cms\Contracts\Report\ReportQuery;
use Cms\Contracts\Report\ReportResult;
use Cms\Contracts\Report\ReportTable;
use Cms\Extension\Api\PluginContext;

/**
 * The SEO audit (ADR-041): what the audit found on live pages, problems
 * first, then information, by language and content type. It shows the
 * audit's current state; the period does not apply.
 */
final readonly class AuditReport implements ReportInterface
{
    public function __construct(private PluginContext $context) {}

    public function filters(): array
    {
        return [ReportFilter::TYPE, ReportFilter::LANGUAGE];
    }

    public function description(): string
    {
        return 'advanced-seo.report.description';
    }

    public function run(ReportQuery $query): ReportResult
    {
        $typeNames = [];
        foreach ($this->context->content()->types() as $type) {
            $typeNames[$type['key']] = $type['name'][$query->locale] ?? $type['name']['en'] ?? $type['key'];
        }
        $pages = $this->context->database()->table('pages');
        if ($query->language !== null) {
            $pages->where('language', $query->language);
        }
        if ($query->type !== null) {
            $pages->where('type', $query->type);
        }
        $problems = new FindingRows($this->context, Checks::PROBLEM, $query->type, $query->language, $typeNames);
        $information = new FindingRows($this->context, Checks::INFORMATION, $query->type, $query->language, $typeNames);
        $columns = [
            new ReportColumn('title', 'advanced-seo.report.page', href: $query->contentTitles ? '/admin/content/{type}/{uuid}' : null),
            new ReportColumn('path', 'advanced-seo.report.address'),
            new ReportColumn('language', 'advanced-seo.report.language'),
            new ReportColumn('type_name', 'advanced-seo.report.type'),
            new ReportColumn('kind', 'advanced-seo.report.finding', ReportColumn::LABEL, 'advanced-seo.finding.'),
            new ReportColumn('detail', 'advanced-seo.report.detail'),
            new ReportColumn('type', 'advanced-seo.report.type_key', hidden: true),
            new ReportColumn('uuid', 'advanced-seo.report.uuid', hidden: true),
        ];

        return new ReportResult(
            figures: [
                new ReportFigure('advanced-seo.report.pages', $pages->count()),
                new ReportFigure('advanced-seo.report.problems', $problems->count()),
                new ReportFigure('advanced-seo.report.information', $information->count()),
            ],
            tables: [
                new ReportTable('problems', 'advanced-seo.report.problems', $columns, $problems, 'advanced-seo.report.no_problems'),
                new ReportTable('information', 'advanced-seo.report.information', $columns, $information, 'advanced-seo.report.no_information'),
            ],
        );
    }
}
