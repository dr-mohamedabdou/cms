<?php

declare(strict_types=1);

namespace CmsUniversity;

/**
 * A programme as the module shows it, built from an item in the content
 * API's representation (or a theme list's). Values of the wrong shape are
 * dropped, never shown.
 */
final readonly class ProgrammeView
{
    public const string UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /** An application address: https, a host, and no spaces or quotes. */
    private const string HTTPS = '#^https://[^\s/?\#"\'<>\\\\]+(?:[/?\#][^\s"\'<>\\\\]*)?$#Di';

    private const string DATE = '/^\d{4}-\d{2}-\d{2}$/D';

    /**
     * @param list<string> $modes
     * @param list<string> $languages
     * @param list<array{requirement: string, note: string}> $requirements
     * @param list<string> $outcomes
     * @param list<array{label: string, amount: float, period: string}> $tuition
     * @param list<string> $intakes
     * @param list<array{period: string, courses: list<string>}> $plan
     * @param array<string, list<string>> $terms
     */
    private function __construct(
        public string $uuid,
        public string $title,
        public string $language,
        public string $url,
        public string $excerpt,
        public string $code,
        public string $award,
        public ?int $duration,
        public string $unit,
        public ?int $credits,
        public array $modes,
        public array $languages,
        public string $campus,
        public string $accreditation,
        public array $requirements,
        public array $outcomes,
        public array $tuition,
        public array $intakes,
        public string $deadline,
        public string $applyUrl,
        public string $email,
        public string $phone,
        public array $plan,
        public array $terms,
    ) {}

    /**
     * @param array<mixed> $item an item: uuid, title, language, url or path, excerpt, fields, terms
     */
    public static function from(array $item): self
    {
        $fields = self::map($item['fields'] ?? []);
        $requirements = [];
        foreach (self::rows($fields['requirements'] ?? null) as $row) {
            $requirement = self::text($row, 'requirement');
            if ($requirement !== '') {
                $requirements[] = ['requirement' => $requirement, 'note' => self::text($row, 'note')];
            }
        }
        $outcomes = [];
        foreach (self::rows($fields['outcomes'] ?? null) as $row) {
            $outcome = self::text($row, 'outcome');
            if ($outcome !== '') {
                $outcomes[] = $outcome;
            }
        }
        $tuition = [];
        foreach (self::rows($fields['tuition'] ?? null) as $row) {
            $label = self::text($row, 'label');
            $amount = $row['amount'] ?? null;
            $period = self::text($row, 'period');
            if ($label !== '' && (is_int($amount) || is_float($amount)) && $amount >= 0) {
                $tuition[] = ['label' => $label, 'amount' => (float) $amount, 'period' => isset(Schema::PERIODS[$period]) ? $period : ''];
            }
        }
        $plan = [];
        foreach (self::rows($fields['study_plan'] ?? null) as $row) {
            $period = self::text($row, 'period');
            if ($period !== '') {
                $plan[] = ['period' => $period, 'courses' => self::uuids($row['courses'] ?? null)];
            }
        }
        $unit = self::text($fields, 'duration_unit');
        $deadline = self::text($fields, 'deadline');
        $apply = self::text($fields, 'apply_url');
        $email = self::text($fields, 'email');
        $terms = [];
        foreach (self::map($item['terms'] ?? []) as $taxonomy => $uuids) {
            if (is_string($taxonomy)) {
                $terms[$taxonomy] = self::uuids($uuids);
            }
        }
        $intakes = self::choices($fields['intakes'] ?? null, Schema::MONTHS);

        return new self(
            is_string($item['uuid'] ?? null) ? $item['uuid'] : '',
            is_string($item['title'] ?? null) ? $item['title'] : '',
            is_string($item['language'] ?? null) ? $item['language'] : '',
            is_string($item['url'] ?? null) ? $item['url'] : (is_string($item['path'] ?? null) ? $item['path'] : ''),
            is_string($item['excerpt'] ?? null) ? $item['excerpt'] : '',
            self::text($fields, 'code'),
            self::text($fields, 'award'),
            self::integer($fields['duration'] ?? null),
            isset(Schema::UNITS[$unit]) ? $unit : '',
            self::integer($fields['credits'] ?? null),
            self::choices($fields['modes'] ?? null, array_keys(Schema::MODES)),
            self::choices($fields['languages'] ?? null, array_keys(Schema::LANGUAGES)),
            self::text($fields, 'campus'),
            self::text($fields, 'accreditation'),
            $requirements,
            $outcomes,
            $tuition,
            $intakes,
            preg_match(self::DATE, $deadline) === 1 ? $deadline : '',
            preg_match(self::HTTPS, $apply) === 1 ? $apply : '',
            filter_var($email, FILTER_VALIDATE_EMAIL) !== false ? $email : '',
            self::text($fields, 'phone'),
            $plan,
            $terms,
        );
    }

    /**
     * Whether the application deadline has passed on $today (the site's
     * date, YYYY-MM-DD). A programme without a deadline has none to pass.
     */
    public function closed(string $today): bool
    {
        return $this->deadline !== '' && $this->deadline < $today;
    }

    /**
     * @return array<mixed>
     */
    public static function map(mixed $value): array
    {
        return is_object($value) ? get_object_vars($value) : (is_array($value) ? $value : []);
    }

    /**
     * @return list<array<mixed>>
     */
    public static function rows(mixed $value): array
    {
        $rows = [];
        foreach (is_array($value) ? $value : [] as $row) {
            $row = self::map($row);
            if ($row !== []) {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Item or term UUIDs, lower case, without repeats or other values.
     *
     * @return list<string>
     */
    public static function uuids(mixed $value): array
    {
        $uuids = [];
        foreach (is_array($value) ? $value : (is_string($value) ? [$value] : []) as $uuid) {
            if (is_string($uuid) && preg_match(self::UUID, strtolower($uuid)) === 1) {
                $uuids[strtolower($uuid)] = true;
            }
        }

        return array_keys($uuids);
    }

    /**
     * @param array<mixed> $fields
     */
    public static function text(array $fields, string $key): string
    {
        $value = $fields[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    public static function integer(mixed $value): ?int
    {
        return is_int($value) || (is_float($value) && floor($value) === $value) ? (int) $value : null;
    }

    /**
     * The given values that are in $allowed, in $allowed's order.
     *
     * @param list<string> $allowed
     *
     * @return list<string>
     */
    private static function choices(mixed $value, array $allowed): array
    {
        $given = is_array($value) ? array_filter($value, 'is_string') : [];

        return array_values(array_filter($allowed, static fn(string $key): bool => in_array($key, $given, true)));
    }
}
