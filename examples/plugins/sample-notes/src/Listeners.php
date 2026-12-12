<?php

declare(strict_types=1);

namespace SampleNotes;

use Cms\Extension\Api\Event\PluginEvent;
use Cms\Extension\Api\PluginContext;

/** Event listener, filter, theme hook and Twig function of the plugin. */
final class Listeners
{
    /** Keeps a note of every published item. */
    public function published(PluginEvent $event, PluginContext $context): void
    {
        $context->database()->table('notes')->insert([
            'title' => 'Published: ' . $event->string('type'),
            'content_uuid' => $event->string('uuid'),
            'created_at' => $context->clock()->now(),
        ]);
    }

    /**
     * Adds the public notes page to the default language's sitemap.
     *
     * @param list<array<string, mixed>> $entries
     *
     * @return list<array<string, mixed>>
     */
    public function sitemap(array $entries, PluginContext $context, string $language): array
    {
        if ($language === $context->site()->defaultLanguage) {
            $entries[] = ['path' => '/sample-notes'];
        }

        return $entries;
    }

    /**
     * @param array<string, mixed> $vars
     */
    public function head(array $vars, PluginContext $context): string
    {
        return '<meta name="generator-plugin" content="sample-notes">';
    }

    /** {{ sample_notes_count() }} in a theme. */
    public function count(PluginContext $context): int
    {
        return $context->database()->table('notes')->count();
    }
}
