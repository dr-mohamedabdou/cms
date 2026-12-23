<?php

declare(strict_types=1);

namespace Cms\Content\Schema;

use Cms\Content\ContentPermissions;
use Cms\Content\Field\FieldGroup;
use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Field\FieldTypeRegistry;
use Cms\Content\Field\Type\GroupField;
use Cms\Content\Json;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Psr\Clock\ClockInterface;

/**
 * Manages field groups and their fields (`content_types.manage`).
 *
 * Input keys: key (create only), name (language => text), types (content
 * type keys), position (`main` or `sidebar`), sort, and fields: a list of
 * {key, type, label, help, config, required, translatable, indexed}, where
 * config is an array or a JSON object (nested fields of groups and
 * repeaters go in config.fields). Field values already saved in revisions
 * are kept when a field is removed; they are simply no longer shown.
 */
final readonly class FieldGroupService
{
    public const int MAX_FIELDS = 100;

    public function __construct(
        private FieldGroupRepository $groups,
        private FieldTypeRegistry $fieldTypes,
        private ContentTypeRepository $contentTypes,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private Connection $db,
        private ClockInterface $clock,
    ) {}

    /**
     * @param array<string, mixed> $input
     *
     * @param string $source "admin", or "plugin:{slug}" for a group a plugin owns
     *
     * @throws ValidationException
     */
    public function create(array $input, string $source = 'admin'): FieldGroup
    {
        $this->authorizer->authorize(ContentPermissions::TYPES_MANAGE);
        $key = SchemaInput::key($input['key'] ?? null);
        $errors = [];
        if (preg_match(SchemaInput::KEY, $key) !== 1) {
            $errors['key'] = 'validation.content.key';
        } elseif ($this->groups->find($key) !== null) {
            $errors['key'] = 'validation.content.key_taken';
        }
        [$values, $fields] = $this->normalize($input, $errors);
        $now = $this->clock->now();
        $this->db->transaction(function () use ($key, $values, $fields, $now, $source): void {
            $id = $this->groups->insertGroup($values + ['key' => $key, 'source' => $source, 'created_at' => $now, 'updated_at' => $now]);
            $this->groups->replaceFields($id, self::rows($fields, $now));
        });
        $this->audit->record('field_group.created', 'field_group', $key, ['fields' => array_column($fields, 'key')]);

        return $this->require($key);
    }

    /**
     * @param array<string, mixed> $input as for create(), without key
     *
     * @throws ValidationException
     */
    public function update(string $key, array $input): FieldGroup
    {
        $this->authorizer->authorize(ContentPermissions::TYPES_MANAGE);
        $group = $this->require($key);
        $errors = [];
        [$values, $fields] = $this->normalize($input, $errors);
        $now = $this->clock->now();
        $this->db->transaction(function () use ($group, $values, $fields, $now): void {
            $this->groups->updateGroup($group->id, $values + ['updated_at' => $now]);
            $this->groups->replaceFields($group->id, self::rows($fields, $now));
        });
        $this->audit->record('field_group.updated', 'field_group', $key, ['fields' => array_column($fields, 'key')]);

        return $this->require($key);
    }

    public function delete(string $key): void
    {
        $this->authorizer->authorize(ContentPermissions::TYPES_MANAGE);
        $group = $this->require($key);
        $this->groups->deleteGroup($group->id);
        $this->audit->record('field_group.deleted', 'field_group', $key);
    }

    public function require(string $key): FieldGroup
    {
        return $this->groups->find($key) ?? throw ValidationException::single('group', 'validation.content.field_group');
    }

    /**
     * Checks a list of field definitions (recursively for groups and repeaters).
     *
     * @param array<string, string> $errors
     *
     * @return list<array<string, mixed>> normalized field arrays
     */
    public function normalizeFields(mixed $input, string $prefix, int $depth, array &$errors): array
    {
        if (!is_array($input)) {
            return [];
        }
        $fields = [];
        $keys = [];
        foreach (array_values($input) as $index => $data) {
            $path = $prefix . $index;
            if (!is_array($data)) {
                $errors[$path] = 'validation.invalid';

                continue;
            }
            $key = SchemaInput::key($data['key'] ?? null);
            $type = is_string($data['type'] ?? null) ? trim($data['type']) : '';
            if ($key === '' && $type === '') {
                continue; // an empty row of the form
            }
            if (preg_match(SchemaInput::KEY, $key) !== 1) {
                $errors[$path . '.key'] = 'validation.content.key';
            } elseif (isset($keys[$key])) {
                $errors[$path . '.key'] = 'validation.content.key_taken';
            }
            $keys[$key] = true;
            if (!$this->fieldTypes->has($type)) {
                $errors[$path . '.type'] = 'validation.content.unknown_type';

                continue;
            }
            $config = $data['config'] ?? [];
            if (is_string($config)) {
                $config = trim($config) === '' ? [] : json_decode($config, true);
            }
            if (!is_array($config) || ($config !== [] && array_is_list($config))) {
                $errors[$path . '.config'] = 'validation.content.config_json';

                continue;
            }
            $config = array_filter($config, 'is_string', ARRAY_FILTER_USE_KEY);
            foreach ($this->fieldTypes->get($type)->validateConfig($config) as $error) {
                $errors[$path . '.config'] ??= $error;
            }
            if (in_array($type, ['group', 'repeater'], true)) {
                if ($depth >= GroupField::MAX_DEPTH - 1) {
                    $errors[$path . '.config'] = 'validation.content.too_deep';
                } else {
                    $config['fields'] = $this->normalizeFields($config['fields'] ?? [], $path . '.config.fields.', $depth + 1, $errors);
                }
            }
            $fields[] = [
                'key' => $key,
                'type' => $type,
                'label' => SchemaInput::texts($data['label'] ?? null, $path . '.label', 191, true, $errors),
                'help' => SchemaInput::texts($data['help'] ?? null, $path . '.help', 500, false, $errors),
                'config' => $config,
                'required' => SchemaInput::bool($data['required'] ?? false),
                'translatable' => !array_key_exists('translatable', $data) || SchemaInput::bool($data['translatable']),
                'indexed' => SchemaInput::bool($data['indexed'] ?? false),
            ];
        }
        if (count($fields) > self::MAX_FIELDS) {
            $errors[rtrim($prefix, '.')] = 'validation.content.too_many';
        }

        return $fields;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $errors
     *
     * @return array{0: array<string, mixed>, 1: list<array<string, mixed>>}
     *
     * @throws ValidationException
     */
    private function normalize(array $input, array &$errors): array
    {
        $name = SchemaInput::texts($input['name'] ?? null, 'name', 128, true, $errors);
        $types = [];
        foreach (is_array($input['types'] ?? null) ? $input['types'] : [] as $type) {
            if (!is_string($type) || $this->contentTypes->find($type) === null) {
                $errors['types'] = 'validation.content.type';
            } else {
                $types[] = $type;
            }
        }
        $position = is_string($input['position'] ?? null) ? $input['position'] : 'main';
        if (!in_array($position, ['main', 'sidebar'], true)) {
            $errors['position'] = 'validation.invalid';
        }
        $sort = $input['sort'] ?? 0;
        $sort = is_int($sort) ? $sort : (is_string($sort) && preg_match('/^-?\d{1,4}$/D', trim($sort)) === 1 ? (int) trim($sort) : (is_string($sort) && trim($sort) === '' ? 0 : 100000));
        if (abs($sort) > 9999) {
            $errors['sort'] = 'validation.invalid';
        }
        $fields = $this->normalizeFields($input['fields'] ?? [], 'fields.', 0, $errors);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return [[
            'name' => Json::encode($name),
            'location_rules' => Json::encode([['type' => 'content_type', 'in' => array_values(array_unique($types))]]),
            'position' => $position,
            'sort' => $sort,
        ], $fields];
    }

    /**
     * @param list<array<string, mixed>> $fields
     *
     * @return list<array<string, mixed>>
     */
    private static function rows(array $fields, \DateTimeImmutable $now): array
    {
        $rows = [];
        foreach ($fields as $sort => $field) {
            $rows[] = [
                'key' => $field['key'],
                'type' => $field['type'],
                'label' => Json::encode((object) $field['label']),
                'help' => Json::encode((object) $field['help']),
                'config' => Json::encode((object) $field['config']),
                'is_required' => $field['required'],
                'is_translatable' => $field['translatable'],
                'is_indexed' => $field['indexed'],
                'sort' => $sort,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        return $rows;
    }
}
