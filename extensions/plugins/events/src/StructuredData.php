<?php

declare(strict_types=1);

namespace CmsEvents;

use Cms\Extension\Api\PluginContext;

/**
 * Filter seo.structured_data: a schema.org Event for an event's page, so
 * search engines can show its date and place.
 */
final class StructuredData
{
    /**
     * @param list<array<string, mixed>> $nodes
     * @param array{uuid: string, type: string, language: string, url: string} $item
     *
     * @return list<array<string, mixed>>
     */
    public function add(array $nodes, PluginContext $context, array $item): array
    {
        if ($item['type'] !== Schema::TYPE) {
            return $nodes;
        }
        $found = $context->content()->find($item['uuid']);
        $event = $found === null ? null : EventView::from($found);
        if ($event === null) {
            return $nodes;
        }
        $zone = new \DateTimeZone($context->site()->timezone);
        $format = $event->allDay ? 'Y-m-d' : 'Y-m-d\TH:i:sP';
        $node = [
            '@type' => 'Event',
            'name' => $event->title,
            'url' => $item['url'],
            'startDate' => $event->start->setTimezone($zone)->format($format),
            'endDate' => $event->end->setTimezone($zone)->format($format),
            'eventStatus' => 'https://schema.org/EventScheduled',
            'eventAttendanceMode' => $event->attendance(),
            'inLanguage' => $item['language'],
        ];
        if ($event->excerpt !== '') {
            $node['description'] = $event->excerpt;
        }
        $locations = [];
        if ($event->venue !== '' || $event->address !== '') {
            $locations[] = array_filter(['@type' => 'Place', 'name' => $event->venue !== '' ? $event->venue : null, 'address' => $event->address !== '' ? (preg_replace('/\s*\R\s*/u', ', ', $event->address) ?? '') : null], static fn(mixed $v): bool => $v !== null);
        }
        if ($event->online !== null) {
            $locations[] = ['@type' => 'VirtualLocation', 'url' => self::absolute($context, $event->online['url'])];
        }
        if ($locations !== []) {
            $node['location'] = count($locations) === 1 ? $locations[0] : $locations;
        }
        if ($event->registration !== null) {
            $node['offers'] = ['@type' => 'Offer', 'url' => self::absolute($context, $event->registration['url'])];
        }
        $nodes[] = $node;

        return $nodes;
    }

    private static function absolute(PluginContext $context, string $url): string
    {
        return str_starts_with($url, '/') ? $context->site()->url($url) : $url;
    }
}
