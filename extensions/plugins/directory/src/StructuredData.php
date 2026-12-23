<?php

declare(strict_types=1);

namespace CmsDirectory;

use Cms\Extension\Api\PluginContext;

/**
 * Filter seo.structured_data: a schema.org Person on a profile page (with
 * only the contact details the site shows) and an Organization on a
 * department's page.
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
        if ($item['type'] !== Schema::PERSON && $item['type'] !== Schema::UNIT) {
            return $nodes;
        }
        $found = $context->content()->find($item['uuid']);
        if ($found === null) {
            return $nodes;
        }
        if ($item['type'] === Schema::UNIT) {
            $unit = UnitView::from($found);
            $nodes[] = array_filter([
                '@type' => 'Organization',
                'name' => $unit->title,
                'alternateName' => $unit->shortName !== '' ? $unit->shortName : null,
                'url' => $item['url'],
                'email' => $unit->email !== '' ? $unit->email : null,
                'telephone' => $unit->phone !== '' ? $unit->phone : null,
                'parentOrganization' => ['@type' => 'Organization', 'name' => $context->site()->name],
            ], static fn(mixed $v): bool => $v !== null);

            return $nodes;
        }
        $person = PersonView::from($found, Privacy::of($context));
        $node = [
            '@type' => 'Person',
            'name' => $person->title,
            'url' => $item['url'],
        ];
        if ($person->position !== '') {
            $node['jobTitle'] = $person->position;
        }
        if ($person->email !== '') {
            $node['email'] = 'mailto:' . $person->email;
        }
        if ($person->dial() !== '') {
            $node['telephone'] = $person->dial();
        }
        $organization = ['@type' => 'Organization', 'name' => $context->site()->name];
        if ($person->unit !== null) {
            $unit = $context->content()->find($person->unit);
            if ($unit !== null && ($unit['type'] ?? null) === Schema::UNIT && ($unit['status'] ?? null) === 'published') {
                $organization = ['@type' => 'Organization', 'name' => UnitView::from($unit)->title, 'parentOrganization' => $organization];
            }
        }
        $node['worksFor'] = $organization;
        $nodes[] = $node;

        return $nodes;
    }
}
