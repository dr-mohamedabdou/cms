<?php

declare(strict_types=1);

namespace CmsAdvancedSeo;

use Cms\Extension\Api\PluginContext;

/**
 * The hourly task (ADR-041): starts a pass over every live page once a day
 * and works through it in chunks of CHUNK, for at most BUDGET seconds per
 * run, resuming where it stopped. A finished pass forgets the pages it did
 * not see (they stopped being live without an event the module heard).
 */
final class Pass
{
    public const int CHUNK = 200;
    public const float BUDGET = 10.0;
    public const int INTERVAL = 86_400;
    private const int PAGE = 50;

    public function run(PluginContext $context): string
    {
        $store = new Store($context);
        $now = $context->clock()->now();
        $cursor = self::cursor($store->state('cursor'));
        if ($cursor === null) {
            $last = $store->state('finished_at');
            if ($last !== null && $now->getTimestamp() - (int) $last < self::INTERVAL) {
                return 'Nothing to do: the last pass finished less than a day ago.';
            }
            $cursor = ['started' => $now->getTimestamp(), 'type' => 0, 'language' => 0, 'offset' => 0];
        }
        $started = microtime(true);
        $checked = 0;
        do {
            [$cursor, $count, $done] = $this->chunk($context, $cursor);
            $checked += $count;
        } while (!$done && microtime(true) - $started < self::BUDGET);

        if (!$done) {
            $store->setState('cursor', (string) json_encode($cursor, JSON_THROW_ON_ERROR));

            return sprintf('Checked %d pages; the pass continues at the next run.', $checked);
        }
        $since = (new \DateTimeImmutable('@' . $cursor['started']));
        $forgotten = 0;
        while (($stale = $store->staleSince($since, 200)) !== []) {
            foreach ($stale as $item) {
                $store->forget($item);
                $forgotten++;
            }
        }
        $store->setState('cursor', null);
        $store->setState('finished_at', (string) $now->getTimestamp());

        return sprintf('Checked %d pages; the pass is finished (%d pages no longer live were removed).', $checked, $forgotten);
    }

    /**
     * Checks up to CHUNK pages from the cursor.
     *
     * @param array{started: int, type: int, language: int, offset: int} $cursor
     *
     * @return array{0: array{started: int, type: int, language: int, offset: int}, 1: int, 2: bool}
     */
    private function chunk(PluginContext $context, array $cursor): array
    {
        $types = array_column($context->content()->types(), 'key');
        $languages = $context->site()->languages;
        $auditor = new Auditor($context);
        $checked = 0;
        while ($checked < self::CHUNK) {
            $type = $types[$cursor['type']] ?? null;
            if ($type === null) {
                return [$cursor, $checked, true];
            }
            $language = $languages[$cursor['language']] ?? null;
            if ($language === null) {
                $cursor = ['type' => $cursor['type'] + 1, 'language' => 0, 'offset' => 0] + $cursor;
                continue;
            }
            $items = $context->content()->query($type, $language, [], 'published', self::PAGE, $cursor['offset'])['items'];
            foreach ($items as $item) {
                $auditor->checkItem($item);
            }
            $checked += count($items);
            $cursor = count($items) < self::PAGE
                ? ['language' => $cursor['language'] + 1, 'offset' => 0] + $cursor
                : ['offset' => $cursor['offset'] + self::PAGE] + $cursor;
        }

        return [$cursor, $checked, false];
    }

    /**
     * @return array{started: int, type: int, language: int, offset: int}|null
     */
    private static function cursor(?string $json): ?array
    {
        $value = $json === null ? null : json_decode($json, true);
        if (!is_array($value)) {
            return null;
        }
        foreach (['started', 'type', 'language', 'offset'] as $key) {
            if (!is_int($value[$key] ?? null)) {
                return null;
            }
        }

        return ['started' => $value['started'], 'type' => $value['type'], 'language' => $value['language'], 'offset' => $value['offset']];
    }
}
