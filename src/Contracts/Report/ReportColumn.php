<?php

declare(strict_types=1);

namespace Cms\Contracts\Report;

/**
 * One column of a report table (ADR-036). Cells are scalars; the type says
 * how the core shows them. Exports always carry the raw value.
 */
final readonly class ReportColumn
{
    public const string TEXT = 'text';
    public const string NUMBER = 'number';
    /** Seconds, shown as a duration. */
    public const string DURATION = 'duration';
    /** UTC "Y-m-d H:i:s", shown in the site's time zone. */
    public const string DATETIME = 'datetime';
    /** A local date "Y-m-d" (a day, the first day of a week, or "Y-m" for a month). */
    public const string DATE = 'date';
    /** A suffix of a translation key: the cell shows "{prefix}{value}" translated. */
    public const string LABEL = 'label';
    /** Bytes, shown in KB, MB or GB. */
    public const string BYTES = 'bytes';

    /** @var list<string> */
    public const array TYPES = [self::TEXT, self::NUMBER, self::DURATION, self::DATETIME, self::DATE, self::LABEL, self::BYTES];

    /**
     * @param string $label a translation key
     * @param string $prefix for LABEL columns, the start of the translation key
     * @param string|null $href an admin path for a link, such as
     *                          "/admin/content/{type}/{uuid}": each {key} is the row's value in that column
     * @param bool $hidden left out of the screen but kept in exports (UUIDs)
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $type = self::TEXT,
        public string $prefix = '',
        public ?string $href = null,
        public bool $hidden = false,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]{0,47}$/D', $key) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid report column key "%s".', $key));
        }
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException(sprintf('Unknown report column type "%s".', $type));
        }
        if ($href !== null && preg_match('#^/admin/[a-z0-9/_{}.-]*$#D', $href) !== 1) {
            throw new \InvalidArgumentException(sprintf('A report link must be an admin path, not "%s".', $href));
        }
    }
}
