<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Schema\ContentTypeService;
use Cms\Content\Schema\FieldGroupService;
use Cms\Content\Schema\TaxonomyService;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Extension\Api\ContentModel;
use Cms\Foundation\Application;

/**
 * Content types and taxonomies owned by a plugin (source "plugin:{slug}"),
 * created through the same services as the content-model screens, so the
 * same validation, permission check and audit entry apply.
 *
 * @internal
 */
final readonly class ContentModelService implements ContentModel
{
    public function __construct(private string $slug, private Application $app) {}

    public function source(): string
    {
        return 'plugin:' . $this->slug;
    }

    public function defineType(array $definition): void
    {
        $key = is_string($definition['key'] ?? null) ? $definition['key'] : '';
        $existing = $this->app->make(ContentTypeRepository::class)->find($key);
        $service = $this->app->make(ContentTypeService::class);
        if ($existing === null) {
            $service->create($definition, $this->source());
        } elseif ($existing->source === $this->source()) {
            unset($definition['key']);
            $service->update($key, $definition);
        } else {
            throw ValidationException::single('key', 'validation.content.key_taken');
        }
    }

    public function defineTaxonomy(array $definition): void
    {
        $key = is_string($definition['key'] ?? null) ? $definition['key'] : '';
        $existing = $this->app->make(TaxonomyRepository::class)->find($key);
        $service = $this->app->make(TaxonomyService::class);
        if ($existing === null) {
            $service->create($definition, $this->source());
        } elseif ($existing->source === $this->source()) {
            unset($definition['key']);
            $service->update($key, $definition);
        } else {
            throw ValidationException::single('key', 'validation.content.key_taken');
        }
    }

    public function defineFieldGroup(array $definition): void
    {
        $key = is_string($definition['key'] ?? null) ? $definition['key'] : '';
        $types = $this->app->make(ContentTypeRepository::class);
        foreach (is_array($definition['types'] ?? null) ? $definition['types'] : [] as $type) {
            $found = is_string($type) ? $types->find($type) : null;
            if ($found !== null && $found->source !== $this->source()) {
                throw ValidationException::single('types', 'validation.content.type');
            }
        }
        $existing = $this->app->make(FieldGroupRepository::class)->find($key);
        $service = $this->app->make(FieldGroupService::class);
        if ($existing === null) {
            $service->create($definition, $this->source());
        } elseif ($existing->source === $this->source()) {
            unset($definition['key']);
            $service->update($key, $definition);
        } else {
            throw ValidationException::single('key', 'validation.content.key_taken');
        }
    }

    public function removeUnused(): array
    {
        $kept = [];
        $db = $this->app->make(Connection::class);
        foreach ($this->app->make(TaxonomyRepository::class)->all() as $taxonomy) {
            if ($taxonomy->source !== $this->source()) {
                continue;
            }
            if ($db->table('terms')->where('taxonomy_id', $taxonomy->id)->exists()) {
                $kept[] = $taxonomy->key;
            } else {
                $this->app->make(TaxonomyService::class)->delete($taxonomy->key);
            }
        }
        $types = $this->app->make(ContentTypeRepository::class);
        foreach ($types->all() as $type) {
            if ($type->source !== $this->source()) {
                continue;
            }
            if ($types->hasItems($type->id)) {
                $kept[] = $type->key;
            } else {
                $this->app->make(ContentTypeService::class)->delete($type->key);
            }
        }

        foreach ($this->app->make(FieldGroupRepository::class)->all() as $group) {
            if ($group->source !== $this->source()) {
                continue;
            }
            $left = array_filter($group->contentTypes, static fn(string $key): bool => $types->find($key) !== null);
            if ($left === []) {
                $this->app->make(FieldGroupService::class)->delete($group->key);
            }
        }

        return $kept;
    }
}
