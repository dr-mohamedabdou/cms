<?php

declare(strict_types=1);

namespace Cms\Search;

use Cms\Content\Block\BlockTypeRegistry;
use Cms\Content\Field\FieldDefinitions;
use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\RevisionRepository;
use Cms\Content\Markup\InlineMarkup;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Search\SearchDocument;
use Cms\Search\Text\SearchText;

/**
 * Builds an item's search document from its live revision (ADR-034): the
 * one routing uses, the published revision or the working one before the
 * first publication. Text comes from the title, the excerpt, text-like
 * block attributes (any block type, plugins' included) and text-like
 * custom fields, nested groups and repeaters included, except fields whose
 * config has "search": false (ADR-039).
 *
 * @internal
 */
final readonly class DocumentBuilder
{
    public const int TITLE_WEIGHT = 5;
    public const int EXCERPT_WEIGHT = 3;
    public const int BODY_WEIGHT = 1;

    /** Body text beyond this many characters is not indexed. */
    public const int MAX_BODY = 200_000;

    private const array TEXT_TYPES = ['text', 'textarea', 'rich_text'];

    public function __construct(
        private RevisionRepository $revisions,
        private BlockTypeRegistry $blockTypes,
        private FieldGroupRepository $fieldGroups,
        private InlineMarkup $markup,
    ) {}

    public function build(ContentItem $item): ?SearchDocument
    {
        $revisionId = $item->publishedRevisionId ?? $item->currentRevisionId;
        $revision = $revisionId === null ? null : $this->revisions->find($revisionId);
        if ($revision === null) {
            return null;
        }
        $texts = [];
        $this->blocks($revision->blocks, $texts);
        $this->fields($this->fieldGroups->fieldsFor($item->typeKey), $revision->fields, $texts);
        $body = mb_substr(implode("\n", array_filter($texts, static fn(string $text): bool => trim($text) !== '')), 0, self::MAX_BODY);

        $terms = [];
        foreach ([[$revision->title, self::TITLE_WEIGHT], [$revision->excerpt, self::EXCERPT_WEIGHT], [$body, self::BODY_WEIGHT]] as [$text, $weight]) {
            foreach (SearchText::terms($text) as $term) {
                $terms[$term] = ($terms[$term] ?? 0) + $weight;
            }
        }

        return new SearchDocument(
            $item->uuid,
            $item->language,
            $item->typeKey,
            $revision->title,
            $revision->excerpt,
            $body,
            $terms,
            $item->publishedAt ?? $item->publishAt ?? $item->createdAt,
        );
    }

    /**
     * @param array<mixed> $blocks
     * @param list<string> $texts
     */
    private function blocks(array $blocks, array &$texts): void
    {
        foreach ($blocks as $block) {
            if (!is_array($block) || !is_string($block['type'] ?? null)) {
                continue;
            }
            if ($this->blockTypes->has($block['type'])) {
                $this->fields($this->blockTypes->get($block['type'])->attributes(), is_array($block['attrs'] ?? null) ? $block['attrs'] : [], $texts);
            }
            if (is_array($block['children'] ?? null)) {
                $this->blocks($block['children'], $texts);
            }
        }
    }

    /**
     * @param list<FieldDefinition> $definitions
     * @param array<mixed> $values
     * @param list<string> $texts
     */
    private function fields(array $definitions, array $values, array &$texts): void
    {
        foreach ($definitions as $definition) {
            $value = $values[$definition->key] ?? null;
            if (($definition->config['search'] ?? true) === false) {
                // Left out on purpose (ADR-039), such as contact details a site may hide.
                continue;
            }
            if (in_array($definition->type, self::TEXT_TYPES, true) && is_string($value)) {
                $texts[] = $this->text($definition, $value);
            } elseif ($definition->type === 'group' && is_array($value)) {
                $this->fields(FieldDefinitions::nested($definition->config), $value, $texts);
            } elseif ($definition->type === 'repeater' && is_array($value)) {
                $nested = FieldDefinitions::nested($definition->config);
                foreach ($value as $row) {
                    if (is_array($row)) {
                        $this->fields($nested, $row, $texts);
                    }
                }
            }
        }
    }

    private function text(FieldDefinition $definition, string $value): string
    {
        if ($definition->type === 'rich_text') {
            return $this->markup->toPlainText($value);
        }
        if (($definition->config['code'] ?? false) === true) {
            // Sanitised HTML (the html block): its text only.
            return html_entity_decode(strip_tags(preg_replace('#<(br|/p|/div|/li|/h[1-6]|/td|/th|/tr)\b[^>]*>#i', "$0\n", $value) ?? $value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        // A web address (an embed's URL) is not text to search.
        return preg_match('#^[a-z][a-z0-9+.-]*://\S*$#Di', trim($value)) === 1 ? '' : $value;
    }
}
