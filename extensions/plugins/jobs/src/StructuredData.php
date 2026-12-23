<?php

declare(strict_types=1);

namespace CmsJobs;

use Cms\Extension\Api\PluginContext;

/**
 * Filter seo.structured_data: a schema.org JobPosting on a vacancy's page
 * while it is open. A closed vacancy gets none, so search engines drop it.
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
        if ($found === null) {
            return $nodes;
        }
        $job = JobView::from($found);
        if (!$job->open($context->clock()->now())) {
            return $nodes;
        }
        $site = $context->site();
        $zone = new \DateTimeZone($site->timezone);
        $posted = is_string($found['published_at'] ?? null) ? $found['published_at'] : null;
        $node = [
            '@type' => 'JobPosting',
            'title' => $job->title,
            'description' => $job->excerpt !== '' ? $job->excerpt : $job->title,
            'url' => $item['url'],
            'hiringOrganization' => ['@type' => 'Organization', 'name' => $site->name, 'sameAs' => $site->url('/')],
            'inLanguage' => $item['language'],
        ];
        if ($posted !== null) {
            $node['datePosted'] = (new \DateTimeImmutable($posted))->setTimezone($zone)->format('Y-m-d');
        }
        if ($job->closes !== null) {
            $node['validThrough'] = $job->closes->setTimezone($zone)->format('Y-m-d\TH:i:sP');
        }
        if ($job->employment !== '') {
            $node['employmentType'] = Schema::EMPLOYMENT[$job->employment][0];
        }
        if ($job->location !== '') {
            $node['jobLocation'] = ['@type' => 'Place', 'address' => $job->location];
        }
        if ($job->remote) {
            $node['jobLocationType'] = 'TELECOMMUTE';
        }
        if ($job->reference !== '') {
            $node['identifier'] = ['@type' => 'PropertyValue', 'name' => $site->name, 'value' => $job->reference];
        }
        $nodes[] = $node;

        return $nodes;
    }
}
