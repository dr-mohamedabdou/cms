<?php

declare(strict_types=1);

namespace Cms\Content\Schema;

use Cms\Content\ContentPermissions;
use Cms\Content\Json;
use Cms\Content\Type\ContentType;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Type\ContentTypeSaved;
use Cms\Content\Workflow\WorkflowRepository;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Auth\PermissionRegistrarInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Manages content types (`content_types.manage`, ADR-025). A new type
 * registers its six permissions; the core types cannot be deleted, and a
 * type that has items cannot be deleted either.
 *
 * Input keys: key (create only), name and name_plural (language => text),
 * hierarchical, routable, has_archive, url_base (language => slug),
 * archive_views (ADR-038; left as it is when absent),
 * supports (features), workflow (workflow key).
 */
final readonly class ContentTypeService
{
    public function __construct(
        private ContentTypeRepository $types,
        private WorkflowRepository $workflows,
        private PermissionRegistrarInterface $permissions,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private Connection $db,
        private ClockInterface $clock,
        private EventDispatcherInterface $events,
    ) {}

    /**
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     */
    public function create(array $input, string $source = 'admin'): ContentType
    {
        $this->authorizer->authorize(ContentPermissions::TYPES_MANAGE);
        $key = SchemaInput::key($input['key'] ?? null);
        $errors = [];
        if (preg_match(SchemaInput::KEY, $key) !== 1 || in_array($key, ContentPermissions::RESERVED_TYPE_KEYS, true)) {
            $errors['key'] = 'validation.content.key';
        } elseif ($this->types->find($key) !== null) {
            $errors['key'] = 'validation.content.key_taken';
        }
        $values = $this->normalize($input, $errors);
        $now = $this->clock->now();
        $type = $this->db->transaction(function () use ($key, $values, $now, $source): ContentType {
            $this->types->insert($values + ['key' => $key, 'source' => $source, 'settings' => $values['settings'] ?? '{}', 'is_system' => false, 'created_at' => $now, 'updated_at' => $now]);
            $type = $this->types->find($key) ?? throw new \LogicException('The content type was not stored.');
            $this->permissions->register(ContentPermissions::typeDefinitions($key, array_map(mb_strtolower(...), $type->namePlural)), self::source($key));

            return $type;
        });
        $this->audit->record('content_type.created', 'content_type', $key, ['name' => $type->name]);

        return $type;
    }

    /**
     * @param array<string, mixed> $input as for create(), without key
     *
     * @throws ValidationException
     */
    public function update(string $key, array $input): ContentType
    {
        $this->authorizer->authorize(ContentPermissions::TYPES_MANAGE);
        $type = $this->require($key);
        $errors = [];
        $values = $this->normalize($input, $errors);
        if ($type->isHierarchical && !(bool) $values['is_hierarchical'] && $this->db->table('content_items')->where('content_type_id', $type->id)->whereNotNull('parent_id')->exists()) {
            throw ValidationException::single('hierarchical', 'validation.content.has_children');
        }
        if (isset($values['settings'])) {
            $values['settings'] = Json::encode(['archive_views' => Json::decodeArray($values['settings'])['archive_views'] ?? []] + $type->settings);
        }
        $this->types->update($type->id, $values + ['updated_at' => $this->clock->now()]);
        $this->audit->record('content_type.updated', 'content_type', $key, ['name' => $values['name']]);
        $updated = $this->require($key);
        $this->events->dispatch(new ContentTypeSaved($updated));

        return $updated;
    }

    /**
     * @throws ValidationException
     */
    public function delete(string $key): void
    {
        $this->authorizer->authorize(ContentPermissions::TYPES_MANAGE);
        $type = $this->require($key);
        if ($type->isSystem) {
            throw ValidationException::single('key', 'validation.content.system_type');
        }
        if ($this->types->hasItems($type->id)) {
            throw ValidationException::single('key', 'validation.content.type_has_items');
        }
        $this->db->transaction(function () use ($type): void {
            $this->types->delete($type->id);
            $keys = array_map(static fn($d): string => $d->key, ContentPermissions::typeDefinitions($type->key, []));
            $this->permissions->unregister($keys, self::source($type->key));
        });
        $this->audit->record('content_type.deleted', 'content_type', $key);
    }

    public function require(string $key): ContentType
    {
        return $this->types->find($key) ?? throw ValidationException::single('type', 'validation.content.type');
    }

    private static function source(string $key): string
    {
        return 'content_type:' . $key;
    }

    /**
     * @param array<string, mixed> $input
     * @param array<string, string> $errors
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function normalize(array $input, array &$errors): array
    {
        $name = SchemaInput::texts($input['name'] ?? null, 'name', 64, true, $errors);
        $plural = SchemaInput::texts($input['name_plural'] ?? null, 'name_plural', 64, true, $errors);
        $urlBase = SchemaInput::urlBases($input['url_base'] ?? null, 'url_base', $errors);
        $supports = ['title'];
        foreach (is_array($input['supports'] ?? null) ? $input['supports'] : [] as $feature) {
            if (!is_string($feature) || !in_array($feature, ContentType::FEATURES, true)) {
                $errors['supports'] = 'validation.invalid';
            } elseif (!in_array($feature, $supports, true)) {
                $supports[] = $feature;
            }
        }
        $hierarchical = SchemaInput::bool($input['hierarchical'] ?? false);
        if (!$hierarchical) {
            $supports = array_values(array_diff($supports, ['parent']));
        }
        $workflow = $this->workflows->findByKey(SchemaInput::key($input['workflow'] ?? null));
        if ($workflow === null) {
            $errors['workflow'] = 'validation.invalid';
        }
        $views = array_key_exists('archive_views', $input) ? self::archiveViews($input['archive_views'], $errors) : null;
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return [
            'name' => Json::encode($name),
            'name_plural' => Json::encode($plural),
            'is_hierarchical' => $hierarchical,
            'is_routable' => SchemaInput::bool($input['routable'] ?? false),
            'has_archive' => SchemaInput::bool($input['has_archive'] ?? false),
            'url_base' => $urlBase === [] ? null : Json::encode($urlBase),
            'supports' => Json::encode($supports),
            'workflow_id' => $workflow?->id,
        ] + ($views === null ? [] : ['settings' => Json::encode(['archive_views' => $views])]);
    }

    /**
     * Archive views (ADR-038): up to four, each {key, label (language =>
     * text), where, sort}. The first is the archive's default; the others
     * are reached with ?view={key}. where and sort are checked against the
     * type's indexed fields when the archive is shown, since the fields may
     * be defined after the type.
     *
     * @param array<string, string> $errors
     *
     * @return list<array{key: string, label: array<string, string>, where: array<string, mixed>, sort: string}>
     */
    private static function archiveViews(mixed $input, array &$errors): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > ContentType::MAX_ARCHIVE_VIEWS) {
            $errors['archive_views'] = 'validation.invalid';

            return [];
        }
        $views = [];
        $keys = [];
        foreach ($input as $i => $view) {
            $path = 'archive_views.' . $i;
            $view = is_array($view) ? $view : [];
            $key = SchemaInput::key($view['key'] ?? null);
            if (preg_match(SchemaInput::KEY, $key) !== 1 || isset($keys[$key])) {
                $errors[$path . '.key'] = 'validation.content.key';
            }
            $keys[$key] = true;
            $label = SchemaInput::texts($view['label'] ?? null, $path . '.label', 64, true, $errors);
            $where = $view['where'] ?? [];
            $whereOk = is_array($where) && ($where === [] || !array_is_list($where)) && count($where) <= 10;
            $whereMap = [];
            foreach ($whereOk ? $where : [] as $field => $condition) {
                if (!is_string($field) || preg_match(SchemaInput::KEY, $field) !== 1) {
                    $whereOk = false;
                } else {
                    $whereMap[$field] = $condition;
                }
            }
            if (!$whereOk) {
                $errors[$path . '.where'] = 'validation.invalid';
            }
            $sort = is_string($view['sort'] ?? null) ? $view['sort'] : '-published';
            if (preg_match('/^-?[a-z][a-z0-9_]{0,63}$/D', $sort) !== 1) {
                $errors[$path . '.sort'] = 'validation.invalid';
            }
            $views[] = ['key' => $key, 'label' => $label, 'where' => $whereMap, 'sort' => $sort];
        }

        return $views;
    }
}
