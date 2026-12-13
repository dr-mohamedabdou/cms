<?php

declare(strict_types=1);

namespace Cms\Admin\Content;

use Cms\Content\Block\BlockTypeRegistry;
use Cms\Content\Block\Type\HtmlBlock;
use Cms\Content\ContentPermissions;
use Cms\Content\Field\FieldDefinitions;
use Cms\Content\Field\FieldTypeRegistry;
use Cms\Content\Field\Type\RelationField;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Json;
use Cms\Content\Pattern\BlockPattern;
use Cms\Content\Pattern\PatternLibrary;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Media\Field\MediaField;
use Cms\Media\MediaPresenter;
use Cms\Media\MediaRepository;

/**
 * Builds the view model of the content editor: one widget per field (with
 * its name, id, label, value and error) and the nested block list. Form
 * names use brackets (`blocks[0][attrs][text]`); error keys and ids use the
 * dot paths the services report (`blocks.0.attrs.text`).
 *
 * @internal
 */
final class EditorView
{
    public const int RELATION_CANDIDATES = 100;

    /** @var array<string, list<array{value: string, label: string}>> */
    private array $candidateCache = [];

    public function __construct(
        private readonly FieldTypeRegistry $fieldTypes,
        private readonly BlockTypeRegistry $blockTypes,
        private readonly ContentTypeRepository $contentTypes,
        private readonly ContentItemRepository $items,
        private readonly TranslatorInterface $translator,
        private readonly MediaRepository $media,
        private readonly MediaPresenter $presenter,
        private readonly AuthorizerInterface $authorizer,
        private readonly PatternLibrary $patterns,
    ) {}

    /** Content language whose patterns are offered while blocks() runs; null: none (regions). */
    private ?string $patternLanguage = null;

    /**
     * @param list<FieldDefinition> $fields
     * @param array<mixed> $values form-shaped values
     * @param array<string, string> $errors
     *
     * @return list<array<string, mixed>>
     */
    public function fields(array $fields, array $values, array $errors, string $locale): array
    {
        $widgets = [];
        foreach ($fields as $field) {
            $widgets[] = $this->widget($field, $values[$field->key] ?? null, 'fields[' . $field->key . ']', 'fields.' . $field->key, $field->key, $errors, $locale, null);
        }

        return $widgets;
    }

    /**
     * @param array<mixed> $blocks form-shaped blocks
     * @param array<string, string> $errors
     *
     * @param string|null $language the content's language, to offer its block patterns (ADR-032)
     *
     * @return array{blocks: list<array<string, mixed>>, add_types: list<array{value: string, label: string}>, add_patterns: list<array{label: string, options: list<array{value: string, label: string}>}>}
     */
    public function blocks(array $blocks, array $errors, string $locale, ?string $language = null): array
    {
        $this->patternLanguage = $language;
        try {
            return [
                'blocks' => $this->blockList(array_values($blocks), null, [], $errors, $locale),
                'add_types' => $this->addTypes(null, $locale),
                'add_patterns' => $this->addPatterns(null, $locale),
            ];
        } finally {
            $this->patternLanguage = null;
        }
    }

    /**
     * Every error with a readable label, for the error summary.
     *
     * @param array<string, string> $errors
     * @param list<array<string, mixed>> $widgets fields, blocks and their nested widgets
     *
     * @return list<array{id: string, label: string, error: string}>
     */
    public function summary(array $errors, array $widgets, string $locale): array
    {
        $labels = [];
        $collect = static function (array $list) use (&$collect, &$labels): void {
            foreach ($list as $widget) {
                if (!is_array($widget)) {
                    continue;
                }
                if (is_string($widget['error_key'] ?? null) && is_string($widget['label'] ?? null)) {
                    $labels[$widget['error_key']] = $widget['label'];
                }
                foreach (['widgets', 'children', 'attrs', 'rows'] as $nested) {
                    if (is_array($widget[$nested] ?? null)) {
                        $collect($widget[$nested]);
                    }
                }
            }
        };
        $collect($widgets);
        $summary = [];
        foreach ($errors as $key => $error) {
            $label = $labels[$key] ?? null;
            if ($label === null) {
                foreach ($labels as $prefix => $candidate) {
                    if (str_starts_with($key, $prefix . '.')) {
                        $label = $candidate;
                    }
                }
            }
            $summary[] = ['id' => self::id($key), 'label' => $label ?? $this->translator->translate('content.field.' . explode('.', $key)[0], [], $locale), 'error' => $error];
        }

        return $summary;
    }

    public static function id(string $errorKey): string
    {
        return 'f-' . str_replace('.', '-', $errorKey);
    }

    /**
     * @param list<mixed> $blocks
     * @param list<string> $path
     * @param array<string, string> $errors
     *
     * @return list<array<string, mixed>>
     */
    private function blockList(array $blocks, ?BlockTypeInterface $parent, array $path, array $errors, string $locale): array
    {
        $views = [];
        $count = count($blocks);
        foreach ($blocks as $index => $block) {
            if (!is_array($block) || !is_string($block['type'] ?? null) || !$this->blockTypes->has($block['type'])) {
                continue;
            }
            $type = $this->blockTypes->get($block['type']);
            $blockPath = [...$path, (string) $index];
            $dotPath = implode('.', $blockPath);
            $name = 'blocks[' . implode('][children][', $blockPath) . ']';
            $errorBase = 'blocks.' . implode('.children.', $blockPath);
            $attrs = is_array($block['attrs'] ?? null) ? $block['attrs'] : [];
            $widgets = [];
            // Without content.html_raw an html block is kept as it is: shown, movable and removable, not editable (ADR-032).
            $readonly = $type->name() === HtmlBlock::NAME && !$this->authorizer->isAllowed(ContentPermissions::HTML_RAW);
            foreach ($type->attributes() as $field) {
                $widgets[] = ['readonly' => $readonly] + $this->widget($field, $attrs[$field->key] ?? null, $name . '[attrs][' . $field->key . ']', $errorBase . '.attrs.' . $field->key, '', $errors, $locale, $type->name());
            }
            $children = $type->children() === null ? null : $this->blockList(
                array_values(is_array($block['children'] ?? null) ? $block['children'] : []),
                $type,
                $blockPath,
                $errors,
                $locale,
            );
            $views[] = [
                'type' => $type->name(),
                'label' => $this->translator->translate($type->label(), [], $locale),
                'position' => $index + 1,
                'count' => $count,
                'path' => $dotPath,
                'name' => $name,
                'id' => 'block-' . str_replace('.', '-', $dotPath),
                'error_key' => $errorBase,
                'error' => $errors[$errorBase] ?? null,
                'error_id' => self::id($errorBase),
                'attrs' => $widgets,
                'children' => $children,
                'add_types' => $type->children() === null ? [] : $this->addTypes($type, $locale),
                'add_patterns' => $type->children() === null ? [] : $this->addPatterns($type->name(), $locale),
                'fixed_children' => $type->children() !== null && count($type->children()) === 1,
                'can_move' => true,
            ];
        }

        return $views;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function addTypes(?BlockTypeInterface $parent, string $locale): array
    {
        $types = [];
        $html = $this->authorizer->isAllowed(ContentPermissions::HTML_RAW);
        foreach ($this->blockTypes->allowedIn($parent?->name()) as $name) {
            if ($name === HtmlBlock::NAME && !$html) {
                continue;
            }
            $types[] = ['value' => $name, 'label' => $this->translator->translate($this->blockTypes->get($name)->label(), [], $locale)];
        }

        return $types;
    }

    /**
     * Patterns that may go into this list, grouped by where they come from.
     *
     * @return list<array{label: string, options: list<array{value: string, label: string}>}>
     */
    private function addPatterns(?string $parent, string $locale): array
    {
        if ($this->patternLanguage === null) {
            return [];
        }
        $groups = [];
        foreach ($this->patterns->available($this->patternLanguage, $parent) as $pattern) {
            $groups[$pattern->source][] = ['value' => $pattern->id, 'label' => $pattern->title];
        }
        $result = [];
        foreach ([BlockPattern::SOURCE_REUSABLE, BlockPattern::SOURCE_THEME, BlockPattern::SOURCE_PLUGIN] as $source) {
            if (isset($groups[$source])) {
                $result[] = ['label' => $this->translator->translate('content.pattern.source.' . $source, [], $locale), 'options' => $groups[$source]];
            }
        }

        return $result;
    }

    /**
     * @param array<string, string> $errors
     *
     * @return array<string, mixed>
     */
    private function widget(FieldDefinition $field, mixed $value, string $name, string $errorKey, string $fieldPath, array $errors, string $locale, ?string $block): array
    {
        $type = $this->fieldTypes->has($field->type) ? $this->fieldTypes->get($field->type) : null;
        $value = self::shape($field->type, $value);
        $label = $block !== null && $field->label === [] ? $this->translator->translate('blocks.' . $block . '.' . $field->key, [], $locale) : $field->label($locale);
        $widget = [
            'type' => $field->type,
            'template' => $type?->template() ?? 'admin/content/fields/unknown.html.twig',
            'name' => $name,
            'id' => self::id($errorKey),
            'error_key' => $errorKey,
            'label' => $label,
            'help' => $field->help($locale),
            'required' => $field->required,
            'value' => $value,
            'error' => $errors[$errorKey] ?? null,
            'config' => $field->config,
            'path' => $fieldPath,
            'dom_path' => str_replace('.', '-', $fieldPath),
        ];
        switch ($field->type) {
            case 'select':
            case 'multi_select':
                $widget['options'] = $this->options($field, $locale, $block);
                break;
            case 'relation':
                $widget['options'] = $this->relationCandidates($field, is_array($value) ? array_values(array_filter($value, 'is_string')) : [], $locale);
                $widget['multiple'] = (is_int($field->config['max'] ?? null) ? $field->config['max'] : 1) > 1;
                break;
            case 'media':
            case 'gallery':
                $widget['media'] = $this->mediaPreviews(is_string($value) ? $value : '', $locale);
                $widget['kinds'] = $field->type === 'gallery' ? ['image'] : MediaField::kinds($field->config);
                break;
            case 'group':
                $nested = FieldDefinitions::nested($field->config);
                $groupValues = is_array($value) ? $value : [];
                $widget['widgets'] = [];
                foreach ($nested as $sub) {
                    $widget['widgets'][] = $this->widget($sub, $groupValues[$sub->key] ?? null, $name . '[' . $sub->key . ']', $errorKey . '.' . $sub->key, $fieldPath === '' ? '' : $fieldPath . '.' . $sub->key, $errors, $locale, null);
                }
                break;
            case 'repeater':
                $nested = FieldDefinitions::nested($field->config);
                $rows = [];
                foreach (is_array($value) ? array_values($value) : [] as $index => $rowValue) {
                    $rowValues = is_array($rowValue) ? $rowValue : [];
                    $rowWidgets = [];
                    foreach ($nested as $sub) {
                        $rowWidgets[] = $this->widget($sub, $rowValues[$sub->key] ?? null, $name . '[' . $index . '][' . $sub->key . ']', $errorKey . '.' . $index . '.' . $sub->key, $fieldPath === '' ? '' : $fieldPath . '.' . $index . '.' . $sub->key, $errors, $locale, null);
                    }
                    $rows[] = ['index' => $index, 'position' => $index + 1, 'path' => $fieldPath . '.' . $index, 'id' => 'row-' . str_replace('.', '-', $fieldPath . '.' . $index), 'widgets' => $rowWidgets];
                }
                $widget['rows'] = $rows;
                break;
        }

        return $widget;
    }

    /**
     * Previews of the media a field names (one UUID per line), in order.
     *
     * @return list<array<string, mixed>>
     */
    private function mediaPreviews(string $value, string $locale): array
    {
        $uuids = array_slice(preg_split('/[\s,]+/', strtolower($value), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 100);
        $found = $this->media->findMany($uuids);
        $previews = [];
        foreach ($uuids as $uuid) {
            if (isset($found[$uuid])) {
                $previews[] = $this->presenter->present($found[$uuid], $locale);
            }
        }

        return $previews;
    }

    /**
     * Coerces a submitted or stored value to the shape the widget template expects.
     */
    private static function shape(string $type, mixed $value): mixed
    {
        $strings = static fn(mixed $v): array => is_array($v) ? array_values(array_filter($v, 'is_string')) : (is_string($v) && $v !== '' ? [$v] : []);

        return match ($type) {
            'link' => [
                'url' => is_array($value) && is_string($value['url'] ?? null) ? $value['url'] : '',
                'text' => is_array($value) && is_string($value['text'] ?? null) ? $value['text'] : '',
            ],
            'multi_select', 'relation' => $strings($value),
            'gallery' => implode("\n", $strings($value)),
            'group', 'repeater' => is_array($value) ? $value : [],
            'boolean' => in_array($value, [true, 1, '1', 'on'], true),
            default => is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : ''),
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function options(FieldDefinition $field, string $locale, ?string $block): array
    {
        $options = [];
        foreach (is_array($field->config['options'] ?? null) ? $field->config['options'] : [] as $option) {
            if (!is_array($option) || !is_string($option['value'] ?? null)) {
                continue;
            }
            $labels = FieldDefinitions::texts($option['label'] ?? []);
            $label = $labels === [] && $block !== null
                ? $this->translator->translate('blocks.' . $block . '.' . $field->key . '.' . $option['value'], [], $locale)
                : Json::pick($labels, $locale, $option['value']);
            $options[] = ['value' => $option['value'], 'label' => $label];
        }

        return $options;
    }

    /**
     * @param list<string> $selected
     *
     * @return list<array{value: string, label: string}>
     */
    private function relationCandidates(FieldDefinition $field, array $selected, string $locale): array
    {
        $typeKeys = RelationField::types($field->config);
        $cacheKey = implode(',', $typeKeys) . '|' . implode(',', $selected);
        if (!isset($this->candidateCache[$cacheKey])) {
            $typeIds = [];
            $typeNames = [];
            foreach ($typeKeys as $key) {
                $type = $this->contentTypes->find($key);
                if ($type !== null) {
                    $typeIds[] = $type->id;
                    $typeNames[$type->id] = $type->name($locale);
                }
            }
            $options = [];
            foreach ($this->items->candidates($typeIds, null, null, self::RELATION_CANDIDATES, $selected) as $item) {
                $options[] = ['value' => $item->uuid, 'label' => $item->title . ' (' . ($typeNames[$item->typeId] ?? $item->typeKey) . ', ' . $item->language . ')'];
            }
            $this->candidateCache[$cacheKey] = $options;
        }

        return $this->candidateCache[$cacheKey];
    }
}
