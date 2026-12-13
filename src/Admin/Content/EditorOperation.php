<?php

declare(strict_types=1);

namespace Cms\Admin\Content;

use Cms\Content\Block\BlockTypeRegistry;

/**
 * Applies a block-editor or repeater button (`op`) to submitted values
 * without saving (ADR-025): add, move and remove blocks, add, move and remove
 * repeater rows, and drop a block at another place in its list
 * (`move:{path}:{index}`, ADR-032). Paths are dot-separated: block paths are indexes
 * (`2.0` = first child of the third block), field paths are keys and row
 * indexes (`speakers.1`). Returns the id of the element to focus next.
 *
 * @internal
 */
final readonly class EditorOperation
{
    public const string ROOT = 'root';
    private const int MAX_OPS_DEPTH = 8;

    public function __construct(private BlockTypeRegistry $blocks) {}

    public static function isEditorOp(string $op): bool
    {
        return preg_match('/^(add|up|down|remove|move|pattern|row-add|row-up|row-down|row-remove):/', $op) === 1;
    }

    /**
     * @param array<mixed> $blocks submitted blocks
     * @param array<mixed> $fields submitted fields
     * @param array<mixed> $addTypes submitted add_type[path] selections
     *
     * @return array{blocks: list<mixed>, fields: array<mixed>, focus: string}
     */
    public function apply(string $op, array $blocks, array $fields, array $addTypes): array
    {
        $blocks = self::reindex($blocks);
        [$action, $path] = array_pad(explode(':', $op, 2), 2, '');
        $to = null;
        if ($action === 'move') {
            [$path, $to] = array_pad(explode(':', $path, 2), 2, '');
            if (preg_match('/^\d{1,4}$/D', $to) !== 1) {
                return ['blocks' => $blocks, 'fields' => $fields, 'focus' => ''];
            }
        }
        $segments = $path === self::ROOT || $path === '' ? [] : explode('.', $path);
        if (count($segments) > self::MAX_OPS_DEPTH || preg_match('/^[a-z0-9_.]*$/D', $path === self::ROOT ? '' : $path) !== 1) {
            return ['blocks' => $blocks, 'fields' => $fields, 'focus' => ''];
        }
        $focus = '';
        switch ($action) {
            case 'add':
                $type = is_string($addTypes[$path === '' ? self::ROOT : $path] ?? null) ? $addTypes[$path === '' ? self::ROOT : $path] : '';
                if ($this->blocks->has($type)) {
                    $list = $segments === [] ? $blocks : self::childList($blocks, $segments);
                    if ($list !== null) {
                        $list[] = $this->newBlock($type);
                        $blocks = $segments === [] ? $list : self::setChildList($blocks, $segments, $list);
                        $focus = 'block-' . implode('-', [...$segments, (string) (count($list) - 1)]);
                    }
                }
                break;
            case 'move':
                if ($segments === []) {
                    break;
                }
                $index = (int) array_pop($segments);
                $list = $segments === [] ? $blocks : self::childList($blocks, $segments);
                if ($list === null || !array_key_exists($index, $list)) {
                    break;
                }
                $target = min((int) $to, count($list) - 1);
                $moved = array_splice($list, $index, 1);
                array_splice($list, $target, 0, $moved);
                $blocks = $segments === [] ? $list : self::setChildList($blocks, $segments, $list);
                $focus = 'block-' . implode('-', [...$segments, (string) $target]);
                break;
            case 'up':
            case 'down':
            case 'remove':
                if ($segments === []) {
                    break;
                }
                $index = (int) array_pop($segments);
                $list = $segments === [] ? $blocks : self::childList($blocks, $segments);
                if ($list === null || !array_key_exists($index, $list)) {
                    break;
                }
                if ($action === 'remove') {
                    array_splice($list, $index, 1);
                    $focus = $list === [] ? 'blocks-heading' : 'block-' . implode('-', [...$segments, (string) min($index, count($list) - 1)]);
                } else {
                    $target = $action === 'up' ? $index - 1 : $index + 1;
                    if (array_key_exists($target, $list)) {
                        [$list[$index], $list[$target]] = [$list[$target], $list[$index]];
                        $focus = 'block-' . implode('-', [...$segments, (string) $target]);
                    }
                }
                $list = array_values($list);
                $blocks = $segments === [] ? $list : self::setChildList($blocks, $segments, $list);
                break;
            case 'row-add':
                $rows = self::get($fields, $segments);
                $rows = is_array($rows) ? array_values($rows) : [];
                $rows[] = [];
                $fields = self::set($fields, $segments, $rows);
                $focus = 'row-' . implode('-', [...$segments, (string) (count($rows) - 1)]);
                break;
            case 'row-up':
            case 'row-down':
            case 'row-remove':
                $index = (int) array_pop($segments);
                $rows = self::get($fields, $segments);
                $rows = is_array($rows) ? array_values($rows) : [];
                if (!array_key_exists($index, $rows)) {
                    break;
                }
                if ($action === 'row-remove') {
                    array_splice($rows, $index, 1);
                    $focus = 'field-' . implode('-', $segments);
                } else {
                    $target = $action === 'row-up' ? $index - 1 : $index + 1;
                    if (array_key_exists($target, $rows)) {
                        [$rows[$index], $rows[$target]] = [$rows[$target], $rows[$index]];
                        $focus = 'row-' . implode('-', [...$segments, (string) $target]);
                    }
                }
                $fields = self::set($fields, $segments, $rows);
                break;
        }

        return ['blocks' => $blocks, 'fields' => $fields, 'focus' => $focus];
    }

    /**
     * The type of the block whose children $path names ("root": null), or
     * false when the path names no block that takes children.
     *
     * @param array<mixed> $blocks
     */
    public function parentAt(array $blocks, string $path): string|false|null
    {
        if ($path === self::ROOT) {
            return null;
        }
        if (preg_match('/^\d{1,4}(?:\.\d{1,4}){0,7}$/D', $path) !== 1) {
            return false;
        }
        $segments = explode('.', $path);
        $index = (int) array_pop($segments);
        $list = $segments === [] ? self::reindex($blocks) : self::childList(self::reindex($blocks), $segments);
        $block = $list[$index] ?? null;
        $type = is_array($block) && is_string($block['type'] ?? null) && $this->blocks->has($block['type']) ? $this->blocks->get($block['type']) : null;

        return $type !== null && $type->children() !== null ? $type->name() : false;
    }

    /**
     * Appends blocks to the list $path names ("root" or a block taking children),
     * for inserting a pattern (ADR-032); focus moves to the first new block.
     *
     * @param array<mixed> $blocks
     * @param list<array<mixed>> $new form-shaped blocks
     *
     * @return array{blocks: list<mixed>, focus: string}|null null when the path names no list
     */
    public function append(array $blocks, string $path, array $new): ?array
    {
        $blocks = self::reindex($blocks);
        $segments = $path === self::ROOT ? [] : explode('.', $path);
        $list = $segments === [] ? $blocks : self::childList($blocks, $segments);
        if ($list === null || $this->parentAt($blocks, $path) === false) {
            return null;
        }
        $first = count($list);
        array_push($list, ...$new);

        return [
            'blocks' => $segments === [] ? $list : self::setChildList($blocks, $segments, $list),
            'focus' => 'block-' . implode('-', [...$segments, (string) $first]),
        ];
    }

    /**
     * @return array{type: string, attrs: array<string, string>, children: list<array<string, mixed>>}
     */
    public function newBlock(string $type): array
    {
        $block = ['type' => $type, 'attrs' => [], 'children' => []];
        $blockType = $this->blocks->get($type);
        // A required choice starts on its first option (a heading's level), so
        // a new block is not invalid before the editor has touched it.
        foreach ($blockType->attributes() as $field) {
            $options = is_array($field->config['options'] ?? null) ? $field->config['options'] : [];
            $first = is_array($options[0] ?? null) ? ($options[0]['value'] ?? null) : null;
            if ($field->type === 'select' && $field->required && is_string($first)) {
                $block['attrs'][$field->key] = $first;
            }
        }
        $children = $blockType->children();
        if ($children !== null && count($children) === 1 && $this->blocks->has($children[0])) {
            for ($i = 0; $i < $blockType->childLimits()[0]; $i++) {
                $block['children'][] = $this->newBlock($children[0]);
            }
        }

        return $block;
    }

    /**
     * @param array<mixed> $blocks
     *
     * @return list<mixed>
     */
    private static function reindex(array $blocks): array
    {
        $result = [];
        foreach (array_values($blocks) as $block) {
            if (is_array($block)) {
                $block['children'] = self::reindex(is_array($block['children'] ?? null) ? $block['children'] : []);
            }
            $result[] = $block;
        }

        return $result;
    }

    /**
     * The children list of the block at $segments, or null.
     *
     * @param list<mixed> $blocks
     * @param list<string> $segments
     *
     * @return list<mixed>|null
     */
    private static function childList(array $blocks, array $segments): ?array
    {
        $list = $blocks;
        foreach ($segments as $segment) {
            $block = $list[(int) $segment] ?? null;
            if (!is_array($block) || !is_array($block['children'] ?? null)) {
                return null;
            }
            $list = array_values($block['children']);
        }

        return $list;
    }

    /**
     * @param list<mixed> $blocks
     * @param list<string> $segments
     * @param list<mixed> $children
     *
     * @return list<mixed>
     */
    private static function setChildList(array $blocks, array $segments, array $children): array
    {
        $index = (int) array_shift($segments);
        if (!isset($blocks[$index]) || !is_array($blocks[$index])) {
            return $blocks;
        }
        $current = is_array($blocks[$index]['children'] ?? null) ? array_values($blocks[$index]['children']) : [];
        $blocks[$index]['children'] = $segments === [] ? $children : self::setChildList($current, $segments, $children);

        return $blocks;
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $segments
     */
    private static function get(array $data, array $segments): mixed
    {
        $value = $data;
        foreach ($segments as $segment) {
            if (!is_array($value)) {
                return null;
            }
            $value = array_values(array_filter(array_keys($value), 'is_int')) === array_keys($value) ? (array_values($value)[(int) $segment] ?? null) : ($value[$segment] ?? null);
        }

        return $value;
    }

    /**
     * @param array<mixed> $data
     * @param list<string> $segments
     *
     * @return array<mixed>
     */
    private static function set(array $data, array $segments, mixed $value): array
    {
        if ($segments === []) {
            return is_array($value) ? $value : $data;
        }
        $key = array_shift($segments);
        $isList = $data !== [] && array_values(array_filter(array_keys($data), 'is_int')) === array_keys($data);
        if ($isList) {
            $data = array_values($data);
            $key = (int) $key;
        }
        $child = $data[$key] ?? [];
        $data[$key] = $segments === [] ? $value : self::set(is_array($child) ? $child : [], $segments, $value);

        return $data;
    }
}
