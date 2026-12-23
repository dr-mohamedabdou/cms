<?php

declare(strict_types=1);

namespace CmsDocuments;

use Cms\Extension\Api\PluginContext;

/**
 * What visitors see of a document (ADR-040): the documents_details() Twig
 * function behind the details block, the block placed on document pages,
 * list entries, the reference and date on list cards, and DigitalDocument
 * structured data.
 */
final class Display
{
    /** Earlier documents listed on a document's page. */
    public const int EARLIER = 20;

    /**
     * documents_details(uuid, language): a document's file, reference,
     * dates, status, replacement and the documents it replaced.
     *
     * @return array<string, mixed>|null
     */
    public function details(PluginContext $context, mixed $uuid = null, mixed $language = null): ?array
    {
        $item = is_string($uuid) && $uuid !== '' ? $context->content()->find($uuid) : null;
        if ($item === null || ($item['type'] ?? null) !== Schema::TYPE) {
            return null;
        }
        $document = DocumentView::from($item);
        $language = self::language($context, $language ?? $document->language);
        $replacement = null;
        if ($document->replacedBy !== null && $document->replacedBy !== $document->uuid) {
            $found = $context->content()->find($document->replacedBy);
            if ($found !== null && ($found['type'] ?? null) === Schema::TYPE && ($found['status'] ?? null) === 'published' && ($found['visibility'] ?? 'public') === 'public') {
                $replacement = self::entry($context, DocumentView::from($found), $language);
            }
        }
        $earlier = [];
        foreach ($context->content()->query(Schema::TYPE, $language, ['replaced_by' => $document->uuid], '-issued', self::EARLIER)['items'] as $found) {
            $earlier[] = self::entry($context, DocumentView::from($found), $language);
        }

        return [
            'id' => 'documents-details-' . substr($document->uuid, 0, 8),
            'status' => $document->status,
            'file' => self::file($context, $document, $language),
            'reference' => $document->reference,
            'issued' => self::date($context, $document->issued, $language),
            'version' => $document->version,
            'owner' => $document->owner,
            'replacement' => $replacement,
            'earlier' => $earlier,
            'text' => [
                'heading' => self::t($context, $language, 'documents.details.heading'),
                'download' => self::t($context, $language, 'documents.details.download'),
                'no_file' => self::t($context, $language, 'documents.details.no_file'),
                'reference' => self::t($context, $language, 'documents.details.reference'),
                'issued' => self::t($context, $language, 'documents.details.issued'),
                'version' => self::t($context, $language, 'documents.details.version'),
                'owner' => self::t($context, $language, 'documents.details.owner'),
                'status' => self::t($context, $language, 'documents.details.status'),
                'state' => self::t($context, $language, 'documents.status.' . ($document->status === '' ? 'current' : $document->status)),
                'superseded' => self::t($context, $language, 'documents.details.superseded'),
                'superseded_by' => self::t($context, $language, 'documents.details.superseded_by'),
                'withdrawn' => self::t($context, $language, 'documents.details.withdrawn'),
                'earlier' => self::t($context, $language, 'documents.details.earlier'),
            ],
        ];
    }

    /**
     * A document as a list entry: title, link, reference, issue date,
     * status and file.
     *
     * @return array<string, mixed>
     */
    public static function entry(PluginContext $context, DocumentView $document, string $language): array
    {
        return [
            'title' => $document->title,
            'url' => self::url($context, $document->url),
            'excerpt' => $document->excerpt,
            'reference' => $document->reference,
            'issued' => self::date($context, $document->issued, $language),
            'status' => $document->status,
            'state' => $document->status === '' ? '' : self::t($context, $language, 'documents.status.' . $document->status),
            'file' => self::file($context, $document, $language),
        ];
    }

    /**
     * The document's file in $language: address, type and size, or null
     * without a public file.
     *
     * @return array{url: string, type: string, size: int, mime: string}|null
     */
    public static function file(PluginContext $context, DocumentView $document, string $language): ?array
    {
        $media = $document->file === null ? null : $context->media()->find($document->file, $language);
        if ($media === null) {
            return null;
        }

        return ['url' => $media['url'], 'type' => strtoupper($media['extension']), 'size' => $media['size'], 'mime' => $media['mime']];
    }

    /**
     * Filter content.render.blocks: on a document's page, the details block
     * is told which document it shows; when the body has none, one is
     * placed first (unless the site turned that off).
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
                $block['attrs'] = ['item' => $item['uuid']];
                $blocks[$i] = $block;
                $found = true;
            }
        }
        if (!$found && $context->settings()->get('auto_details') !== false) {
            array_unshift($blocks, ['type' => Blocks\DetailsBlock::NAME, 'v' => 1, 'attrs' => ['item' => $item['uuid']], 'children' => []]);
        }

        return $blocks;
    }

    /**
     * Filter seo.structured_data: a schema.org DigitalDocument on a
     * document's page.
     *
     * @param list<array<string, mixed>> $nodes
     * @param array{uuid: string, type: string, language: string, url: string} $item
     *
     * @return list<array<string, mixed>>
     */
    public function structuredData(array $nodes, PluginContext $context, array $item): array
    {
        if ($item['type'] !== Schema::TYPE) {
            return $nodes;
        }
        $found = $context->content()->find($item['uuid']);
        if ($found === null) {
            return $nodes;
        }
        $document = DocumentView::from($found);
        $file = self::file($context, $document, $item['language']);
        $nodes[] = array_filter([
            '@type' => 'DigitalDocument',
            'name' => $document->title,
            'url' => $item['url'],
            'inLanguage' => $item['language'],
            'identifier' => $document->reference !== '' ? $document->reference : null,
            'datePublished' => $document->issued !== '' ? $document->issued : null,
            'version' => $document->version !== '' ? $document->version : null,
            'encodingFormat' => $file['mime'] ?? null,
            'contentUrl' => $file['url'] ?? null,
            'publisher' => ['@type' => 'Organization', 'name' => $context->site()->name],
        ], static fn(mixed $v): bool => $v !== null);

        return $nodes;
    }

    /**
     * Hook theme.card_meta: the reference, issue date and status on list
     * cards.
     *
     * @param array<string, mixed> $vars
     */
    public function card(array $vars, PluginContext $context): string
    {
        $item = is_array($vars['item'] ?? null) ? $vars['item'] : [];
        if (($item['type'] ?? null) !== Schema::TYPE) {
            return '';
        }
        $document = DocumentView::from($item);
        $language = self::language($context, $document->language);
        $parts = array_filter([
            $document->reference,
            self::date($context, $document->issued, $language),
            $document->status === '' ? '' : self::t($context, $language, 'documents.status.' . $document->status),
        ], static fn(string $part): bool => $part !== '');
        if ($parts === []) {
            return '';
        }

        return '<p class="card-subtitle text-body-secondary small mb-2 documents-card-meta">' . htmlspecialchars(implode(' · ', $parts), ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . '</p>';
    }

    /** A date (YYYY-MM-DD) in the language's medium style, or ''. */
    public static function date(PluginContext $context, string $date, string $language): string
    {
        if ($date === '') {
            return '';
        }
        try {
            $value = new \DateTimeImmutable($date . ' 12:00', new \DateTimeZone($context->site()->timezone));
        } catch (\Exception) {
            return '';
        }

        return $context->formatDate($value, $language);
    }

    /** A site path as an address with the base path; other values unchanged. */
    public static function url(PluginContext $context, string $path): string
    {
        return str_starts_with($path, '/') && !str_starts_with($path, '//') ? $context->visitor()->url($path) : $path;
    }

    public static function language(PluginContext $context, mixed $language): string
    {
        $site = $context->site();

        return is_string($language) && in_array($language, $site->languages, true) ? $language : $site->defaultLanguage;
    }

    /**
     * @param array<string, int|string> $parameters
     */
    public static function t(PluginContext $context, string $language, string $key, array $parameters = []): string
    {
        return $context->translate($key, $parameters, $language);
    }
}
