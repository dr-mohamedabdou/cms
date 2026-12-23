<?php

declare(strict_types=1);

namespace Cms\Contracts\Report;

/**
 * Validated filters for one run of a report (ADR-036). The period is in UTC:
 * $from is the start of the first local day and $to the start of the day
 * after the last (exclusive), so `created_at >= from AND created_at < to`
 * selects the range. Filters the report did not ask for keep their defaults.
 */
final readonly class ReportQuery
{
    public const string DAY = 'day';
    public const string WEEK = 'week';
    public const string MONTH = 'month';

    /**
     * @param string $group day, week or month
     * @param string $timezone the site's time zone, for local dates
     * @param bool $contentTitles whether the viewer may see item titles (content.view)
     * @param array{action: string, actor_type: string, actor: string, subject_type: string} $audit
     */
    public function __construct(
        public \DateTimeImmutable $from,
        public \DateTimeImmutable $to,
        public string $group,
        public ?string $type,
        public ?string $language,
        public string $timezone,
        public string $locale,
        public bool $contentTitles,
        public int $days = 0,
        public array $audit = ['action' => '', 'actor_type' => '', 'actor' => '', 'subject_type' => ''],
    ) {}
}
