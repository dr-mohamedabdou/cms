<?php

declare(strict_types=1);

namespace Cms\Content\Schema;

use Cms\Content\ContentPermissions;
use Cms\Content\Json;
use Cms\Content\Taxonomy\Taxonomy;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Validation\ValidationException;
use Psr\Clock\ClockInterface;

/**
 * Manages taxonomy definitions (`content_types.manage`). The seeded
 * category and tag taxonomies cannot be deleted.
 *
 * Input keys: key (create only), name, hierarchical, types (content type
 * keys), url_base (language => slug).
 */
final readonly class TaxonomyService
{
    public function __construct(
        private TaxonomyRepository $taxonomies,
        private ContentTypeRepository $contentTypes,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private ClockInterface $clock,
    ) {}

    /**
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     */
    public function create(array $input, string $source = 'admin'): Taxonomy
    {
        $this->authorizer->authorize(ContentPermissions::TYPES_MANAGE);
        $key = SchemaInput::key($input['key'] ?? null);
        $errors = [];
        if (preg_match(SchemaInput::KEY, $key) !== 1) {
            $errors['key'] = 'validation.content.key';
        } elseif ($this->taxonomies->find($key) !== null) {
            $errors['key'] = 'validation.content.key_taken';
        }
        $values = $this->normalize($input, $errors);
        $now = $this->clock->now();
        $this->taxonomies->insertTaxonomy($values + ['key' => $key, 'source' => $source, 'is_system' => false, 'created_at' => $now, 'updated_at' => $now]);
        $this->audit->record('taxonomy.created', 'taxonomy', $key);

        return $this->require($key);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     */
    public function update(string $key, array $input): Taxonomy
    {
        $this->authorizer->authorize(ContentPermissions::TYPES_MANAGE);
        $taxonomy = $this->require($key);
        $errors = [];
        $values = $this->normalize($input, $errors);
        $this->taxonomies->updateTaxonomy($taxonomy->id, $values + ['updated_at' => $this->clock->now()]);
        $this->audit->record('taxonomy.updated', 'taxonomy', $key);

        return $this->require($key);
    }

    /**
     * Deletes a taxonomy with its terms and their assignments.
     *
     * @throws ValidationException
     */
    public function delete(string $key): void
    {
        $this->authorizer->authorize(ContentPermissions::TYPES_MANAGE);
        $taxonomy = $this->require($key);
        if ($taxonomy->isSystem) {
            throw ValidationException::single('key', 'validation.content.system_taxonomy');
        }
        $this->taxonomies->deleteTaxonomy($taxonomy->id);
        $this->audit->record('taxonomy.deleted', 'taxonomy', $key);
    }

    public function require(string $key): Taxonomy
    {
        return $this->taxonomies->find($key) ?? throw ValidationException::single('taxonomy', 'validation.content.taxonomy');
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
        $urlBase = SchemaInput::urlBases($input['url_base'] ?? null, 'url_base', $errors);
        $types = [];
        foreach (is_array($input['types'] ?? null) ? $input['types'] : [] as $type) {
            if (!is_string($type) || $this->contentTypes->find($type) === null) {
                $errors['types'] = 'validation.content.type';
            } else {
                $types[] = $type;
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return [
            'name' => Json::encode($name),
            'is_hierarchical' => SchemaInput::bool($input['hierarchical'] ?? false),
            'content_types' => Json::encode(array_values(array_unique($types))),
            'url_base' => $urlBase === [] ? null : Json::encode($urlBase),
        ];
    }
}
