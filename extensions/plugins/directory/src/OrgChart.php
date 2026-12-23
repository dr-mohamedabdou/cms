<?php

declare(strict_types=1);

namespace CmsDirectory;

use Cms\Extension\Api\PluginContext;

/**
 * The directory_org_chart() Twig function behind the directory/org_chart
 * block (ADR-039): live, public departments from a root (or the top level)
 * down to a depth, as nested lists, each with its heads. Heads are read 50
 * departments at a time, so a chart of 300 departments takes a handful of
 * queries.
 */
final class OrgChart
{
    public const int MAX_DEPTH = 6;

    /**
     * directory_org_chart(attrs, language).
     *
     * @return array<string, mixed>|null
     */
    public function chart(PluginContext $context, mixed $attrs = [], mixed $language = null): ?array
    {
        $attrs = is_array($attrs) ? $attrs : [];
        $language = Display::language($context, $language);
        $root = PersonView::reference($attrs['root'] ?? null);
        $depth = is_int($attrs['depth'] ?? null) || is_float($attrs['depth'] ?? null) ? max(1, min(self::MAX_DEPTH, (int) $attrs['depth'])) : 3;
        // A root shows itself at depth 0 and its levels below; the top level starts at depth 0.
        $units = Units::load($context, $language, $root, $root === null ? $depth - 1 : $depth);
        if ($units->all() === []) {
            return $root === null ? ['nodes' => [], 'text' => ['empty' => $context->translate('directory.chart.empty', [], $language), 'label' => $context->translate('directory.chart.label', [], $language)]] : null;
        }
        $heads = ($attrs['show_heads'] ?? true) !== false ? $this->heads($context, $language, $units) : [];
        $top = $root !== null ? [$root] : array_values(array_map(static fn(UnitView $u): string => $u->uuid, array_filter($units->all(), static fn(UnitView $u): bool => $u->depth === 0)));

        return [
            'nodes' => $this->nodes($context, $units, $heads, $top),
            'text' => [
                'label' => $context->translate('directory.chart.label', [], $language),
                'head' => $context->translate('directory.unit.head', [], $language),
                'comma' => $context->translate('directory.chart.comma', [], $language),
                'empty' => $context->translate('directory.chart.empty', [], $language),
            ],
        ];
    }

    /**
     * @param array<string, list<array<string, mixed>>> $heads
     * @param list<string> $uuids
     *
     * @return list<array<string, mixed>>
     */
    private function nodes(PluginContext $context, Units $units, array $heads, array $uuids): array
    {
        $nodes = [];
        foreach ($uuids as $uuid) {
            $unit = $units->get($uuid);
            if ($unit === null) {
                continue;
            }
            $nodes[] = [
                'name' => $unit->title,
                'short' => $unit->shortName,
                'url' => Display::url($context, $unit->url),
                'heads' => $heads[$uuid] ?? [],
                'children' => $this->nodes($context, $units, $heads, array_map(static fn(UnitView $c): string => $c->uuid, $units->children($uuid))),
            ];
        }

        return $nodes;
    }

    /**
     * The heads of the charted departments, by department.
     *
     * @return array<string, list<array<string, mixed>>>
     */
    private function heads(PluginContext $context, string $language, Units $units): array
    {
        $privacy = Privacy::of($context);
        $heads = [];
        foreach (array_chunk(array_map(static fn(UnitView $u): string => $u->uuid, $units->all()), 50) as $chunk) {
            $offset = 0;
            do {
                $result = $context->content()->query(Schema::PERSON, $language, ['unit' => $chunk, 'head' => true], 'sort_name', 50, $offset);
                foreach ($result['items'] as $item) {
                    $person = PersonView::from($item, $privacy);
                    if ($person->unit !== null) {
                        $heads[$person->unit][] = ['name' => $person->title, 'url' => Display::url($context, $person->url), 'position' => $person->position];
                    }
                }
                $offset += 50;
            } while ($offset < min($result['total'], 500));
        }

        return $heads;
    }
}
