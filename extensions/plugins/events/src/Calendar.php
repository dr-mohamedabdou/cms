<?php

declare(strict_types=1);

namespace CmsEvents;

use Cms\Extension\Api\PluginContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * iCalendar files (RFC 5545): one event, and a feed of upcoming events in
 * one language. Timed events use UTC; all-day events use dates in the
 * site's time zone, with the exclusive end date the format asks for. Text
 * is escaped and lines are folded at 75 octets.
 */
final class Calendar
{
    public function event(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $uuid = strtolower($context->http()->parameter($request, 'event'));
        $item = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid) === 1 ? $context->content()->find($uuid) : null;
        $event = $item !== null && ($item['type'] ?? null) === Schema::TYPE && ($item['status'] ?? null) === 'published' ? EventView::from($item) : null;
        if ($event === null) {
            return $context->http()->html('', 404);
        }

        return $context->http()->download('event-' . substr($event->uuid, 0, 8) . '.ics', 'text/calendar; charset=utf-8', $this->calendar($context, [$event], $event->title));
    }

    public function upcoming(ServerRequestInterface $request, PluginContext $context): ResponseInterface
    {
        $language = Display::language($context, $request->getQueryParams()['language'] ?? null);
        $limit = $context->settings()->get('feed_limit');
        $limit = is_int($limit) ? max(1, min(50, $limit)) : 50;
        $events = [];
        foreach ($context->content()->query(Schema::TYPE, $language, ['end' => ['gte' => 'now']], 'start', $limit)['items'] as $item) {
            $event = EventView::from($item);
            if ($event !== null) {
                $events[] = $event;
            }
        }
        $name = $context->site()->name . ' – ' . $context->translate('events.menu', [], $language);

        return $context->http()->download('events-' . $language . '.ics', 'text/calendar; charset=utf-8', $this->calendar($context, $events, $name));
    }

    /**
     * @param list<EventView> $events
     */
    public function calendar(PluginContext $context, array $events, string $name): string
    {
        $host = parse_url($context->site()->baseUrl, PHP_URL_HOST);
        $host = is_string($host) && $host !== '' ? $host : 'localhost';
        $stamp = $context->clock()->now()->setTimezone(new \DateTimeZone('UTC'))->format('Ymd\THis\Z');
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//CMS//Events 1.0//EN', 'CALSCALE:GREGORIAN', 'METHOD:PUBLISH', 'X-WR-CALNAME:' . self::text($name)];
        foreach ($events as $event) {
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:' . $event->uuid . '@' . $host;
            $lines[] = 'DTSTAMP:' . $stamp;
            if ($event->allDay) {
                [$first, $last] = $event->days($context->site()->timezone);
                $lines[] = 'DTSTART;VALUE=DATE:' . str_replace('-', '', $first);
                $lines[] = 'DTEND;VALUE=DATE:' . (new \DateTimeImmutable($last))->modify('+1 day')->format('Ymd');
            } else {
                $lines[] = 'DTSTART:' . $event->start->format('Ymd\THis\Z');
                $lines[] = 'DTEND:' . $event->end->format('Ymd\THis\Z');
            }
            $lines[] = 'SUMMARY:' . self::text($event->title);
            if ($event->excerpt !== '') {
                $lines[] = 'DESCRIPTION:' . self::text($event->excerpt);
            }
            $place = implode(', ', array_filter([$event->venue, preg_replace('/\s*\R\s*/u', ', ', $event->address) ?? '']));
            if ($place !== '') {
                $lines[] = 'LOCATION:' . self::text($place);
            }
            if ($event->url !== '') {
                $lines[] = 'URL:' . $context->site()->url($event->url);
            }
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';

        return implode("\r\n", array_map(self::fold(...), $lines)) . "\r\n";
    }

    /** Escapes a TEXT value (RFC 5545 §3.3.11); control characters are dropped. */
    public static function text(string $value): string
    {
        $value = preg_replace('/\r\n?/', "\n", $value) ?? '';
        $value = preg_replace('/[\x00-\x08\x0B-\x1F\x7F]/', '', $value) ?? '';

        return str_replace(['\\', ';', ',', "\n"], ['\\\\', '\\;', '\\,', '\\n'], $value);
    }

    /** Folds a line at 75 octets without splitting a UTF-8 character (RFC 5545 §3.1). */
    public static function fold(string $line): string
    {
        $parts = [];
        $current = '';
        foreach (mb_str_split($line, 1, 'UTF-8') as $char) {
            $limit = $parts === [] ? 75 : 74;
            if (strlen($current) + strlen($char) > $limit) {
                $parts[] = $current;
                $current = '';
            }
            $current .= $char;
        }
        $parts[] = $current;

        return implode("\r\n ", $parts);
    }
}
