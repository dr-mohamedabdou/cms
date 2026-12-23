<?php

declare(strict_types=1);

namespace Cms\Contracts\Report;

/**
 * A report (ADR-036): figures, tables and an optional chart computed from
 * the filters it accepts. The core renders it, checks its permission, pages
 * and exports its tables and audits each export. A plugin registers one with
 * PluginRegistrar::report() (capability reports), which also names its title
 * and permission.
 */
interface ReportInterface
{
    /**
     * The filters this report reads, from ReportFilter (a plugin report may
     * use PERIOD, GROUP, TYPE and LANGUAGE).
     *
     * @return list<string>
     */
    public function filters(): array;

    /** A translation key for a sentence that says what the report shows. */
    public function description(): string;

    /**
     * Must not change anything. Item titles may be listed only when
     * $query->contentTitles is true.
     */
    public function run(ReportQuery $query): ReportResult;
}
