<?php

declare(strict_types=1);

namespace Cms\Content\Taxonomy;

use Cms\Content\ContentPermissions;
use Cms\Content\Slug;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Foundation\Uid\IdGenerator;
use Cms\I18n\LanguageRepository;
use Psr\Clock\ClockInterface;

/**
 * Manages terms (`taxonomies.manage`). Translations of a term share a
 * translation group, like content items.
 */
final readonly class TermService
{
    public function __construct(
        private TaxonomyRepository $taxonomies,
        private LanguageRepository $languages,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private Connection $db,
        private IdGenerator $ids,
        private ClockInterface $clock,
    ) {}

    /**
     * @param array<string, mixed> $input name, slug, parent (term UUID), description, sort
     * @param string|null $translationOf UUID of a term in another language this one translates
     *
     * @throws ValidationException
     */
    public function create(string $taxonomyKey, string $language, array $input, ?string $translationOf = null): Term
    {
        $this->authorizer->authorize(ContentPermissions::TAXONOMIES_MANAGE);
        $taxonomy = $this->taxonomies->find($taxonomyKey) ?? throw ValidationException::single('taxonomy', 'validation.content.taxonomy');
        if ($this->languages->find($language) === null) {
            throw ValidationException::single('language', 'validation.language.unknown');
        }
        $group = $this->ids->uuidBytes();
        if ($translationOf !== null) {
            $source = $this->taxonomies->findTerm($translationOf);
            if ($source === null || $source->taxonomyId !== $taxonomy->id) {
                throw ValidationException::single('translation_of', 'validation.invalid');
            }
            if (isset($this->taxonomies->termTranslations($source->translationGroup)[$language])) {
                throw ValidationException::single('language', 'validation.content.translation_exists');
            }
            $group = IdGenerator::uuidToBytes($source->translationGroup);
        }
        $values = $this->normalize($taxonomy, $language, $input, null);
        $now = $this->clock->now();
        $uuid = $this->ids->uuidBytes();

        $this->db->transaction(function () use ($values, $taxonomy, $language, $group, $uuid, $now): void {
            $this->taxonomies->insertTerm($values + [
                'uuid' => $uuid,
                'taxonomy_id' => $taxonomy->id,
                'language_code' => $language,
                'translation_group_uuid' => $group,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
        $term = $this->taxonomies->findTerm(IdGenerator::bytesToUuid($uuid)) ?? throw new \LogicException('The term was not stored.');
        $this->audit->record('term.created', 'term', $term->uuid, ['taxonomy' => $taxonomy->key, 'language' => $language, 'name' => $term->name]);

        return $term;
    }

    /**
     * @param array<string, mixed> $input as for create()
     *
     * @throws ValidationException
     */
    public function update(string $uuid, array $input): Term
    {
        $this->authorizer->authorize(ContentPermissions::TAXONOMIES_MANAGE);
        $term = $this->require($uuid);
        $taxonomy = $this->taxonomyOf($term);
        $values = $this->normalize($taxonomy, $term->language, $input, $term);
        $this->taxonomies->updateTerm($term->id, $values + ['updated_at' => $this->clock->now()]);
        $this->audit->record('term.updated', 'term', $term->uuid, ['name' => $values['name']]);

        return $this->require($uuid);
    }

    public function delete(string $uuid): void
    {
        $this->authorizer->authorize(ContentPermissions::TAXONOMIES_MANAGE);
        $term = $this->require($uuid);
        $this->db->transaction(fn() => $this->taxonomies->deleteTerm($term));
        $this->audit->record('term.deleted', 'term', $term->uuid, ['name' => $term->name, 'language' => $term->language]);
    }

    public function require(string $uuid): Term
    {
        return $this->taxonomies->findTerm($uuid) ?? throw ValidationException::single('term', 'validation.content.term');
    }

    private function taxonomyOf(Term $term): Taxonomy
    {
        foreach ($this->taxonomies->all() as $taxonomy) {
            if ($taxonomy->id === $term->taxonomyId) {
                return $taxonomy;
            }
        }

        throw new \LogicException('A term without a taxonomy.');
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{name: string, slug: string, parent_id: ?int, description: ?string, sort: int}
     */
    private function normalize(Taxonomy $taxonomy, string $language, array $input, ?Term $term): array
    {
        $errors = [];
        $text = static fn(string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';
        $name = $text('name');
        if ($name === '') {
            $errors['name'] = 'validation.required';
        } elseif (mb_strlen($name) > 191 || preg_match('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $name) === 1) {
            $errors['name'] = 'validation.too_long';
        }
        $slug = mb_strtolower($text('slug'));
        if ($slug === '') {
            $slug = Slug::fromText($name);
        }
        if (!Slug::isValid($slug)) {
            $errors['slug'] = 'validation.content.slug';
        } elseif ($this->taxonomies->termSlugTaken($taxonomy->id, $language, $slug, $term?->id)) {
            $errors['slug'] = 'validation.content.slug_taken';
        }
        $parentId = null;
        $parentUuid = $text('parent');
        if ($parentUuid !== '') {
            $parent = $this->taxonomies->findTerm($parentUuid);
            if (!$taxonomy->isHierarchical || $parent === null || $parent->taxonomyId !== $taxonomy->id || $parent->language !== $language
                || ($term !== null && $this->taxonomies->isSelfOrDescendant($parent->id, $term->id))) {
                $errors['parent'] = 'validation.content.parent';
            } else {
                $parentId = $parent->id;
            }
        }
        $description = $text('description');
        if (mb_strlen($description) > 5000) {
            $errors['description'] = 'validation.too_long';
        }
        $sort = $input['sort'] ?? 0;
        $sort = is_int($sort) ? $sort : (is_string($sort) && preg_match('/^-?\d{1,4}$/D', trim($sort)) === 1 ? (int) trim($sort) : (is_string($sort) && trim($sort) === '' ? 0 : 100000));
        if (abs($sort) > 9999) {
            $errors['sort'] = 'validation.invalid';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return ['name' => $name, 'slug' => $slug, 'parent_id' => $parentId, 'description' => $description === '' ? null : $description, 'sort' => $sort];
    }
}
