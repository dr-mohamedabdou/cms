<?php

declare(strict_types=1);

namespace CmsEvents;

use Cms\Extension\Api\PluginContext;

/**
 * An event's details as shown to visitors: dates in the site's time zone
 * and the language's format, the place, the links and whether it is
 * upcoming, happening now or over. Built from an item's fields, as the
 * content API or a theme list gives them.
 */
final readonly class EventView
{
    public const string STORED = 'Y-m-d\TH:i:s\Z';

    /**
     * @param array{url: string, text: string}|null $online
     * @param array{url: string, text: string}|null $registration
     */
    private function __construct(
        public string $uuid,
        public string $title,
        public string $language,
        public string $url,
        public string $excerpt,
        public \DateTimeImmutable $start,
        public \DateTimeImmutable $end,
        public bool $allDay,
        public string $venue,
        public string $address,
        public ?array $online,
        public ?array $registration,
        public string $cost,
    ) {}

    /**
     * @param array<mixed> $item an item: uuid, title, language, url or path, excerpt, fields
     */
    public static function from(array $item): ?self
    {
        $fields = $item['fields'] ?? [];
        $fields = is_object($fields) ? get_object_vars($fields) : (is_array($fields) ? $fields : []);
        $start = self::date($fields['start'] ?? null);
        $end = self::date($fields['end'] ?? null);
        if ($start === null) {
            return null;
        }
        $url = is_string($item['url'] ?? null) ? $item['url'] : (is_string($item['path'] ?? null) ? $item['path'] : '');

        return new self(
            is_string($item['uuid'] ?? null) ? $item['uuid'] : '',
            is_string($item['title'] ?? null) ? $item['title'] : '',
            is_string($item['language'] ?? null) ? $item['language'] : '',
            $url,
            is_string($item['excerpt'] ?? null) ? $item['excerpt'] : '',
            $start,
            // An end before the start (only possible before the guard existed) counts as the start.
            $end === null || $end < $start ? $start : $end,
            ($fields['all_day'] ?? false) === true,
            is_string($fields['venue'] ?? null) ? $fields['venue'] : '',
            is_string($fields['address'] ?? null) ? $fields['address'] : '',
            self::link($fields['online'] ?? null),
            self::link($fields['registration'] ?? null),
            is_string($fields['cost'] ?? null) ? $fields['cost'] : '',
        );
    }

    public static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value)) {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!' . self::STORED, $value, new \DateTimeZone('UTC'));

        return $date === false ? null : $date;
    }

    /** "upcoming", "now" or "past". */
    public function status(\DateTimeImmutable $now): string
    {
        return match (true) {
            $now < $this->start => 'upcoming',
            $now <= $this->end => 'now',
            default => 'past',
        };
    }

    /**
     * The first and last day, in the site's time zone.
     *
     * @return array{string, string}
     */
    public function days(string $timezone): array
    {
        $zone = new \DateTimeZone($timezone);

        return [$this->start->setTimezone($zone)->format('Y-m-d'), $this->end->setTimezone($zone)->format('Y-m-d')];
    }

    /**
     * When, as text: dates only for an all-day event, and the end's date
     * only when it falls on another day.
     */
    public function when(PluginContext $context, string $language, string $dateStyle = 'long'): string
    {
        [$first, $last] = $this->days($context->site()->timezone);
        if ($this->allDay) {
            $from = $context->formatDate($this->start, $language, $dateStyle);

            return $first === $last ? $from : $from . ' – ' . $context->formatDate($this->end, $language, $dateStyle);
        }
        $from = $context->formatDate($this->start, $language, $dateStyle, 'short');
        if ($this->end == $this->start) {
            return $from;
        }
        if ($first === $last) {
            return $from . ' – ' . $context->formatDate($this->end, $language, 'none', 'short');
        }

        return $from . ' – ' . $context->formatDate($this->end, $language, $dateStyle, 'short');
    }

    /** schema.org eventAttendanceMode. */
    public function attendance(): string
    {
        $place = $this->venue !== '' || $this->address !== '';

        return match (true) {
            $place && $this->online !== null => 'https://schema.org/MixedEventAttendanceMode',
            $this->online !== null => 'https://schema.org/OnlineEventAttendanceMode',
            default => 'https://schema.org/OfflineEventAttendanceMode',
        };
    }

    /**
     * @return array{url: string, text: string}|null
     */
    private static function link(mixed $value): ?array
    {
        if (!is_array($value) || !is_string($value['url'] ?? null) || $value['url'] === '') {
            return null;
        }

        return ['url' => $value['url'], 'text' => is_string($value['text'] ?? null) ? $value['text'] : ''];
    }
}
