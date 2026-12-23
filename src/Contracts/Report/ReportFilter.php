<?php

declare(strict_types=1);

namespace Cms\Contracts\Report;

/**
 * The filters a report can accept (ADR-036). Values reach the report already
 * validated in its ReportQuery.
 */
final class ReportFilter
{
    /** A date range in the site's time zone (from and to, inclusive). */
    public const string PERIOD = 'period';
    /** Grouping of time series: day, week or month. */
    public const string GROUP = 'group';
    /** One content type, by key. */
    public const string TYPE = 'type';
    /** One content language, by code. */
    public const string LANGUAGE = 'language';
    /** A number of days (for "not updated for", "no sign-in for"). Core only. */
    public const string DAYS = 'days';
    /** Action, actor type, actor and subject type of audit entries. Core only. */
    public const string AUDIT = 'audit';

    /** @var list<string> */
    public const array ALL = [self::PERIOD, self::GROUP, self::TYPE, self::LANGUAGE, self::DAYS, self::AUDIT];

    /** @var list<string> the filters a plugin report may accept */
    public const array PUBLIC = [self::PERIOD, self::GROUP, self::TYPE, self::LANGUAGE];

    private function __construct() {}
}
