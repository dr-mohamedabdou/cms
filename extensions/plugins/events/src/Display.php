<?php

declare(strict_types=1);

namespace CmsEvents;

use Cms\Extension\Api\PluginContext;

/**
 * What visitors see: the events_upcoming() and events_details() Twig
 * functions behind the blocks, the date line on list cards, and the
 * details placed on an event's own page.
 */
final class Display
{
    public const int MAX_UPCOMING = 12;

    /**
     * events_upcoming(attrs, language): the next events by start, with those
     * happening now unless the block leaves them out (future_only).
     *
     * @return array{events: list<array<string, mixed>>, text: array<string, string>}
     */
    public function upcoming(PluginContext $context, mixed $attrs = [], mixed $language = null): array
    {
        $attrs = is_array($attrs) ? $attrs : [];
        $language = self::language($context, $language);
        $count = $attrs['count'] ?? 3;
        $count = is_int($count) || is_float($count) ? max(1, min(self::MAX_UPCOMING, (int) $count)) : 3;
        $where = ($attrs['future_only'] ?? false) === true ? ['start' => ['gte' => 'now']] : ['end' => ['gte' => 'now']];
        $result = $context->content()->query(Schema::TYPE, $language, $where, 'start', $count);
        $now = $context->clock()->now();
        $events = [];
        foreach ($result['items'] as $item) {
            $event = EventView::from($item);
            if ($event !== null) {
                $events[] = [
                    'title' => $event->title,
                    'url' => $context->visitor()->url($event->url),
                    'when' => $event->when($context, $language, 'medium'),
                    'datetime' => self::iso($context, $event),
                    'venue' => $event->venue,
                    'now' => $event->status($now) === 'now',
                ];
            }
        }

        return ['events' => $events, 'text' => [
            'empty' => $context->translate('events.upcoming.empty', [], $language),
            'now' => $context->translate('events.status.now', [], $language),
            'label' => $context->translate('events.block.upcoming', [], $language),
        ]];
    }

    /**
     * events_details(uuid, language): an event's when, where and links.
     *
     * @return array<string, mixed>|null
     */
    public function details(PluginContext $context, mixed $uuid = null, mixed $language = null): ?array
    {
        $item = is_string($uuid) && $uuid !== '' ? $context->content()->find($uuid) : null;
        $event = $item !== null && ($item['type'] ?? null) === Schema::TYPE ? EventView::from($item) : null;
        if ($event === null) {
            return null;
        }
        $language = self::language($context, $language ?? $event->language);
        $t = static fn(string $key): string => $context->translate($key, [], $language);

        return [
            'id' => 'event-details-' . substr($event->uuid, 0, 8),
            'when' => $event->when($context, $language),
            'datetime' => self::iso($context, $event),
            'status' => $event->status($context->clock()->now()),
            'venue' => $event->venue,
            'address' => $event->address === '' ? [] : preg_split('/\R/u', $event->address),
            'online' => self::link($context, $event->online, $t('events.online.join')),
            'registration' => self::link($context, $event->registration, $t('events.register')),
            'cost' => $event->cost,
            'calendar' => $context->visitor()->url('/events/ical/event/' . $event->uuid),
            'text' => [
                'heading' => $t('events.details.heading'),
                'when' => $t('events.details.when'),
                'where' => $t('events.details.where'),
                'online' => $t('events.details.online'),
                'cost' => $t('events.details.cost'),
                'calendar' => $t('events.calendar.add'),
                'past' => $t('events.status.past'),
                'now' => $t('events.status.now'),
            ],
        ];
    }

    /**
     * Filter content.render.blocks: on an event's page, its details block
     * is told which event it shows; when the body has none, one is placed
     * first (unless the site turned that off).
     *
     * @param array<mixed> $blocks
     * @param array{uuid: string, type: string, language: string}|null $item
     *
     * @return array<mixed>
     */
    public function blocks(array $blocks, PluginContext $context, string $language, ?array $item = null): array
    {
        if ($item === null || $item['type'] !== Schema::TYPE) {
            return $blocks;
        }
        $found = false;
        foreach ($blocks as $i => $block) {
            if (is_array($block) && ($block['type'] ?? null) === Blocks\DetailsBlock::NAME) {
                $block['attrs'] = ['event' => $item['uuid']];
                $blocks[$i] = $block;
                $found = true;
            }
        }
        if (!$found && $context->settings()->get('auto_details') !== false) {
            array_unshift($blocks, ['type' => Blocks\DetailsBlock::NAME, 'v' => 1, 'attrs' => ['event' => $item['uuid']], 'children' => []]);
        }

        return $blocks;
    }

    /**
     * Hook theme.card_meta: an event's date and place in place of the
     * publication date on list cards.
     *
     * @param array<string, mixed> $vars
     */
    public function card(array $vars, PluginContext $context): string
    {
        $item = is_array($vars['item'] ?? null) ? $vars['item'] : [];
        if (($item['type'] ?? null) !== Schema::TYPE) {
            return '';
        }
        $event = EventView::from($item);
        if ($event === null) {
            return '';
        }
        $language = self::language($context, $vars['language'] ?? null);
        $e = static fn(string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $html = '<p class="card-subtitle text-body-secondary small mb-2 events-card-meta"><time datetime="' . $e(self::iso($context, $event)) . '">' . $e($event->when($context, $language, 'medium')) . '</time>';
        if ($event->venue !== '') {
            $html .= '<span aria-hidden="true"> · </span><span class="visually-hidden">, </span>' . $e($event->venue);
        }

        return $html . '</p>';
    }

    /**
     * A link with a site path made into an address, and the fallback text when it has none.
     *
     * @param array{url: string, text: string}|null $link
     *
     * @return array{url: string, text: string}|null
     */
    private static function link(PluginContext $context, ?array $link, string $fallback): ?array
    {
        if ($link === null) {
            return null;
        }

        return [
            'url' => str_starts_with($link['url'], '/') ? $context->visitor()->url($link['url']) : $link['url'],
            'text' => $link['text'] !== '' ? $link['text'] : $fallback,
        ];
    }

    /** The start for <time datetime>: a date for all-day events, else the time with its offset. */
    public static function iso(PluginContext $context, EventView $event): string
    {
        $start = $event->start->setTimezone(new \DateTimeZone($context->site()->timezone));

        return $event->allDay ? $start->format('Y-m-d') : $start->format('Y-m-d\TH:i:sP');
    }

    public static function language(PluginContext $context, mixed $language): string
    {
        $site = $context->site();

        return is_string($language) && in_array($language, $site->languages, true) ? $language : $site->defaultLanguage;
    }
}
