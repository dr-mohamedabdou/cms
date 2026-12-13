<?php

declare(strict_types=1);

namespace Cms\Content\Block;

use Cms\Content\Field\FieldNormalizer;
use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Validation\ValidationException;

/**
 * Validates a submitted block list and returns it in stored form:
 * `[{"type", "v", "attrs", "children"?}, ...]` (ADR-025).
 *
 * @internal
 */
final readonly class BlockTreeNormalizer
{
    public const int MAX_BLOCKS = 1000;
    public const int MAX_DEPTH = 4;

    public function __construct(private BlockTypeRegistry $types, private FieldNormalizer $fields) {}

    /**
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException errors keyed `{i}`, `{i}.attrs.{key}` or `{i}.children.{j}...`
     */
    public function normalize(mixed $input, string $language, \DateTimeZone $timezone): array
    {
        if ($input === null || $input === '') {
            return [];
        }
        if (!is_array($input)) {
            throw ValidationException::single('', 'validation.invalid');
        }
        $count = 0;
        $errors = [];
        $blocks = $this->list($input, null, $this->fields->context($language, $timezone), 1, '', $count, $errors);
        if ($count > self::MAX_BLOCKS) {
            throw ValidationException::single('', 'validation.content.too_many_blocks');
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $blocks;
    }

    /**
     * @param array<mixed> $input
     * @param array<string, string> $errors
     *
     * @return list<array<string, mixed>>
     */
    private function list(array $input, ?BlockTypeInterface $parent, FieldContext $context, int $depth, string $prefix, int &$count, array &$errors): array
    {
        $blocks = [];
        foreach (array_values($input) as $index => $data) {
            $path = $prefix . $index;
            if (++$count > self::MAX_BLOCKS) {
                return $blocks;
            }
            $name = is_array($data) && is_string($data['type'] ?? null) ? $data['type'] : '';
            if (!$this->types->has($name)) {
                $errors[$path] = 'validation.content.block_type';

                continue;
            }
            $type = $this->types->get($name);
            if (!$this->types->isAllowed($type, $parent)) {
                $errors[$path] = 'validation.content.block_placement';

                continue;
            }
            /** @var array<mixed> $data */
            $attrsInput = is_array($data['attrs'] ?? null) ? $data['attrs'] : [];
            $attrs = [];
            foreach ($type->attributes() as $field) {
                try {
                    $attrs[$field->key] = $this->fields->normalizeOne($field, $attrsInput[$field->key] ?? null, $context);
                } catch (ValidationException $e) {
                    foreach ($e->errors as $sub => $error) {
                        $errors[$path . '.attrs.' . $field->key . ($sub === '' ? '' : '.' . $sub)] = $error;
                    }
                }
            }
            if (count($attrs) === count($type->attributes())) {
                $invalid = $type->validate($attrs);
                foreach ($invalid as $key => $error) {
                    $errors[$path . '.attrs.' . $key] = $error;
                }
                if ($invalid === [] && $type instanceof AttributeNormalizerInterface) {
                    $normalized = $type->normalizeAttributes($attrs);
                    $attrs = $normalized['attrs'];
                    foreach ($normalized['errors'] as $key => $error) {
                        $errors[$path . '.attrs.' . $key] = $error;
                    }
                }
            }
            $block = ['type' => $name, 'v' => $type->version(), 'attrs' => $attrs];

            $allowedChildren = $type->children();
            $childInput = is_array($data['children'] ?? null) ? $data['children'] : [];
            if ($allowedChildren !== null) {
                if ($depth >= self::MAX_DEPTH && $childInput !== []) {
                    $errors[$path] = 'validation.content.too_deep';
                }
                $children = $depth >= self::MAX_DEPTH ? [] : $this->list($childInput, $type, $context, $depth + 1, $path . '.children.', $count, $errors);
                [$min, $max] = $type->childLimits();
                if (count($children) < $min || count($children) > $max) {
                    $errors[$path] ??= 'validation.content.block_children';
                }
                $block['children'] = $children;
            } elseif ($childInput !== []) {
                $errors[$path] = 'validation.content.block_children';
            }
            $blocks[] = $block;
        }

        return $blocks;
    }
}
