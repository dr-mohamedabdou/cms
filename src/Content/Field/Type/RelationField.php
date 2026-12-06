<?php

declare(strict_types=1);

namespace Cms\Content\Field\Type;

use Cms\Content\Item\RelationTargets;
use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Content\IndexValue;
use Cms\Contracts\Validation\ValidationException;
use Symfony\Component\Uid\Uuid;

/**
 * Links to other content items by UUID (rule 4), stored as a list of UUIDs
 * and mirrored in content_relations. Config: types (content type keys the
 * targets may have), max (1 to 50, default 1).
 */
final class RelationField extends AbstractFieldType
{
    public function __construct(private readonly RelationTargets $targets) {}

    public function name(): string
    {
        return 'relation';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        if ($input === null || $input === '') {
            return [];
        }
        $input = is_array($input) ? $input : [$input];
        $uuids = [];
        foreach ($input as $value) {
            if ($value === '' || $value === null) {
                continue;
            }
            if (!is_string($value) || !Uuid::isValid($value)) {
                throw ValidationException::single('', 'validation.content.relation');
            }
            $uuids[strtolower($value)] = true;
        }
        $uuids = array_keys($uuids);
        if (count($uuids) > self::intConfig($field->config, 'max', 1)) {
            throw ValidationException::single('', 'validation.content.too_many');
        }
        if ($uuids !== [] && count($this->targets->existing($uuids, self::types($field->config))) !== count($uuids)) {
            throw ValidationException::single('', 'validation.content.relation');
        }

        return $uuids;
    }

    public function indexValues(mixed $value, FieldDefinition $field): array
    {
        return is_array($value) ? array_values(array_map(static fn(mixed $v): IndexValue => IndexValue::reference(is_string($v) ? $v : ''), $value)) : [];
    }

    public function validateConfig(array $config): array
    {
        $errors = [];
        $types = $config['types'] ?? null;
        if (!is_array($types) || $types === [] || !array_is_list($types)) {
            $errors['types'] = 'validation.content.relation_types';
        } else {
            foreach ($types as $type) {
                if (!is_string($type) || preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $type) !== 1) {
                    $errors['types'] = 'validation.content.relation_types';
                }
            }
        }
        self::checkInt($config, 'max', 1, 50, $errors);

        return $errors;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return list<string>
     */
    public static function types(array $config): array
    {
        return array_values(array_filter(is_array($config['types'] ?? null) ? $config['types'] : [], 'is_string'));
    }
}
