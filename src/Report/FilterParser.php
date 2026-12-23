<?php

declare(strict_types=1);

namespace Cms\Report;

use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Report\ReportFilter;
use Cms\Contracts\Report\ReportQuery;
use Cms\Contracts\Site\SiteContext;
use Psr\Clock\ClockInterface;

/**
 * Turns the query string of a report screen or the options of
 * report:export into a ReportQuery (ADR-036). A bad value is reported and
 * replaced by its default, so the report still runs.
 *
 * @internal
 */
final readonly class FilterParser
{
    public const int DEFAULT_DAYS = 30;
    public const int MAX_DAYS = 366;
    public const string DATE = '/^\d{4}-\d{2}-\d{2}$/D';
    private const string AUDIT_TEXT = '/^[\pL\pN ._@:\/-]{0,128}$/uD';
    private const array ACTOR_TYPES = ['user', 'api_token', 'management', 'system', 'plugin', 'cli', 'anonymous'];

    public function __construct(
        private SiteContext $site,
        private ClockInterface $clock,
        private ContentTypeRepository $types,
    ) {}

    /**
     * @param array<string, string> $input from, to, group, type, language, days, action, actor_type, actor, subject_type
     * @param list<string> $filters the report's ReportFilter values
     *
     * @return array{query: ReportQuery, values: array<string, string>, errors: array<string, string>}
     */
    public function parse(array $input, array $filters, string $locale, bool $contentTitles): array
    {
        $errors = [];
        $values = [];
        $zone = new \DateTimeZone($this->site->timezone);
        $today = $this->clock->now()->setTimezone($zone)->setTime(0, 0);
        $to = $today;
        $from = $today->modify(sprintf('-%d days', self::DEFAULT_DAYS - 1));
        if (in_array(ReportFilter::PERIOD, $filters, true)) {
            $givenTo = $this->date($input['to'] ?? '', $zone);
            $givenFrom = $this->date($input['from'] ?? '', $zone);
            if ($givenTo === false) {
                $errors['to'] = 'reports.error.date';
            } elseif ($givenTo !== null) {
                $to = $givenTo;
            }
            if ($givenFrom === false) {
                $errors['from'] = 'reports.error.date';
            } elseif ($givenFrom !== null) {
                $from = $givenFrom;
            } elseif ($givenTo !== null) {
                $from = $to->modify(sprintf('-%d days', self::DEFAULT_DAYS - 1));
            }
            if ($from > $to) {
                $errors['from'] = 'reports.error.order';
                $from = $to->modify(sprintf('-%d days', self::DEFAULT_DAYS - 1));
            } elseif ($from->diff($to)->days >= self::MAX_DAYS) {
                $errors['from'] = 'reports.error.range';
                $from = $to->modify(sprintf('-%d days', self::MAX_DAYS - 1));
            }
            $values['from'] = $from->format('Y-m-d');
            $values['to'] = $to->format('Y-m-d');
        }
        $group = ReportQuery::DAY;
        if (in_array(ReportFilter::GROUP, $filters, true)) {
            $given = $input['group'] ?? '';
            if (in_array($given, [ReportQuery::DAY, ReportQuery::WEEK, ReportQuery::MONTH], true)) {
                $group = $given;
            } elseif ($given !== '') {
                $errors['group'] = 'reports.error.choice';
            }
            $values['group'] = $group;
        }
        $type = null;
        if (in_array(ReportFilter::TYPE, $filters, true)) {
            $given = $input['type'] ?? '';
            if ($given !== '' && $this->types->find($given) !== null) {
                $type = $given;
            } elseif ($given !== '') {
                $errors['type'] = 'reports.error.choice';
            }
            $values['type'] = $type ?? '';
        }
        $language = null;
        if (in_array(ReportFilter::LANGUAGE, $filters, true)) {
            $given = $input['language'] ?? '';
            if ($given !== '' && in_array($given, $this->site->languages, true)) {
                $language = $given;
            } elseif ($given !== '') {
                $errors['language'] = 'reports.error.choice';
            }
            $values['language'] = $language ?? '';
        }
        $days = 0;
        if (in_array(ReportFilter::DAYS, $filters, true)) {
            $given = $input['days'] ?? '';
            if (preg_match('/^\d{1,4}$/D', $given) === 1 && (int) $given >= 1 && (int) $given <= 3650) {
                $days = (int) $given;
            } elseif ($given !== '') {
                $errors['days'] = 'reports.error.days';
            }
            $values['days'] = $days === 0 ? '' : (string) $days;
        }
        $audit = ['action' => '', 'actor_type' => '', 'actor' => '', 'subject_type' => ''];
        if (in_array(ReportFilter::AUDIT, $filters, true)) {
            foreach (['action', 'actor', 'subject_type'] as $field) {
                $given = trim($input[$field] ?? '');
                if (preg_match(self::AUDIT_TEXT, $given) === 1) {
                    $audit[$field] = $given;
                } else {
                    $errors[$field] = 'reports.error.text';
                }
            }
            $given = $input['actor_type'] ?? '';
            if (in_array($given, self::ACTOR_TYPES, true)) {
                $audit['actor_type'] = $given;
            } elseif ($given !== '') {
                $errors['actor_type'] = 'reports.error.choice';
            }
            $values += $audit;
        }
        $utc = new \DateTimeZone('UTC');
        $query = new ReportQuery(
            from: $from->setTimezone($utc),
            to: $to->modify('+1 day')->setTimezone($utc),
            group: $group,
            type: $type,
            language: $language,
            timezone: $this->site->timezone,
            locale: $locale,
            contentTitles: $contentTitles,
            days: $days,
            audit: $audit,
        );

        return ['query' => $query, 'values' => $values, 'errors' => $errors];
    }

    /** @return list<string> */
    public static function actorTypes(): array
    {
        return self::ACTOR_TYPES;
    }

    /** null when empty, false when invalid */
    private function date(string $value, \DateTimeZone $zone): \DateTimeImmutable|false|null
    {
        if ($value === '') {
            return null;
        }
        if (preg_match(self::DATE, $value) !== 1 || !checkdate((int) substr($value, 5, 2), (int) substr($value, 8, 2), (int) substr($value, 0, 4))) {
            return false;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $zone);

        return $date === false ? false : $date;
    }
}
