<?php

declare(strict_types=1);

namespace CmsDirectory;

use Cms\Extension\Api\PluginContext;

/**
 * What visitors see on profile and department pages (ADR-039): the
 * directory_profile() and directory_unit() Twig functions behind the
 * details blocks, the blocks placed on those pages, the position on list
 * cards, the stylesheet link, and the removal of hidden contact details
 * from the content API.
 */
final class Display
{
    /** People listed on a department's page; the rest are in the directory. */
    public const int UNIT_PEOPLE = 50;

    /**
     * directory_profile(uuid, language): a person's details.
     *
     * @return array<string, mixed>|null
     */
    public function profile(PluginContext $context, mixed $uuid = null, mixed $language = null): ?array
    {
        $item = is_string($uuid) && $uuid !== '' ? $context->content()->find($uuid) : null;
        if ($item === null || ($item['type'] ?? null) !== Schema::PERSON) {
            return null;
        }
        $person = PersonView::from($item, Privacy::of($context));
        $language = self::language($context, $language ?? $person->language);
        $unit = null;
        if ($person->unit !== null) {
            $found = $context->content()->find($person->unit);
            $unit = $found !== null && ($found['type'] ?? null) === Schema::UNIT && ($found['status'] ?? null) === 'published' ? UnitView::from($found) : null;
        }
        $manager = null;
        if ($person->manager !== null && $person->manager !== $person->uuid) {
            $found = $context->content()->find($person->manager);
            if ($found !== null && ($found['type'] ?? null) === Schema::PERSON && ($found['status'] ?? null) === 'published') {
                $boss = PersonView::from($found, Privacy::of($context));
                $manager = ['name' => $boss->title, 'url' => self::url($context, $boss->url), 'position' => $boss->position];
            }
        }

        return [
            'id' => 'directory-profile-' . substr($person->uuid, 0, 8),
            'name' => $person->title,
            'position' => $person->position,
            'photo' => $person->photo,
            'unit' => $unit === null ? null : ['name' => $unit->title, 'url' => self::url($context, $unit->url), 'head' => $person->head],
            'manager' => $manager,
            'email' => $person->email,
            'phone' => $person->phone,
            'dial' => $person->dial(),
            'office' => $person->office,
            'vcard' => $context->visitor()->url('/directory/vcard/' . $person->uuid),
            'text' => [
                'heading' => self::t($context, $language, 'directory.profile.heading'),
                'unit' => self::t($context, $language, 'directory.profile.unit'),
                'head' => self::t($context, $language, 'directory.profile.head'),
                'manager' => self::t($context, $language, 'directory.profile.manager'),
                'email' => self::t($context, $language, 'directory.profile.email'),
                'phone' => self::t($context, $language, 'directory.profile.phone'),
                'office' => self::t($context, $language, 'directory.profile.office'),
                'vcard' => self::t($context, $language, 'directory.profile.vcard'),
            ],
        ];
    }

    /**
     * directory_unit(uuid, language): a department's head, contact details,
     * sub-units and people.
     *
     * @return array<string, mixed>|null
     */
    public function unit(PluginContext $context, mixed $uuid = null, mixed $language = null): ?array
    {
        $item = is_string($uuid) && $uuid !== '' ? $context->content()->find($uuid) : null;
        if ($item === null || ($item['type'] ?? null) !== Schema::UNIT) {
            return null;
        }
        $unit = UnitView::from($item);
        $language = self::language($context, $language ?? (is_string($item['language'] ?? null) ? $item['language'] : null));
        $privacy = Privacy::of($context);
        $content = $context->content();
        $heads = [];
        foreach ($content->query(Schema::PERSON, $language, ['unit' => $unit->uuid, 'head' => true], 'sort_name', 10)['items'] as $found) {
            $heads[] = self::person($context, PersonView::from($found, $privacy), null);
        }
        $people = [];
        $result = $content->query(Schema::PERSON, $language, ['unit' => $unit->uuid, 'head' => ['lt' => 1, 'or_none' => true]], 'sort_name', self::UNIT_PEOPLE);
        foreach ($result['items'] as $found) {
            $people[] = self::person($context, PersonView::from($found, $privacy), null);
        }
        $children = [];
        foreach (Units::load($context, $language, $unit->uuid, 1)->all() as $child) {
            if ($child->uuid !== $unit->uuid) {
                $children[] = ['name' => $child->title, 'url' => self::url($context, $child->url)];
            }
        }

        return [
            'id' => 'directory-unit-' . substr($unit->uuid, 0, 8),
            'heads' => $heads,
            'people' => $people,
            'more' => max(0, $result['total'] - count($people)),
            'children' => $children,
            'email' => $unit->email,
            'phone' => $unit->phone,
            'location' => $unit->location === '' ? [] : (preg_split('/\R/u', $unit->location) ?: []),
            'text' => [
                'heading' => self::t($context, $language, 'directory.unit.heading'),
                'head' => self::t($context, $language, 'directory.unit.head'),
                'contact' => self::t($context, $language, 'directory.unit.contact'),
                'email' => self::t($context, $language, 'directory.profile.email'),
                'phone' => self::t($context, $language, 'directory.profile.phone'),
                'location' => self::t($context, $language, 'directory.unit.location'),
                'children' => self::t($context, $language, 'directory.unit.children'),
                'people' => self::t($context, $language, 'directory.unit.people'),
                'more' => self::t($context, $language, 'directory.unit.more', ['count' => max(0, $result['total'] - count($people))]),
            ],
        ];
    }

    /**
     * A person as a list entry: name, link, position, department, and the
     * contact details the site shows.
     *
     * @return array<string, mixed>
     */
    public static function person(PluginContext $context, PersonView $person, ?UnitView $unit): array
    {
        return [
            'name' => $person->title,
            'url' => self::url($context, $person->url),
            'position' => $person->position,
            'head' => $person->head,
            'photo' => $person->photo,
            'unit' => $unit === null ? null : ['name' => $unit->title, 'url' => self::url($context, $unit->url)],
            'email' => $person->email,
            'phone' => $person->phone,
            'dial' => $person->dial(),
        ];
    }

    /**
     * Filter content.render.blocks: on a profile or department page, its
     * details block is told which item it shows; when the body has none,
     * one is placed first (unless the site turned that off).
     *
     * @param array<mixed> $blocks
     * @param array{uuid: string, type: string, language: string}|null $item
     *
     * @return array<mixed>
     */
    public function blocks(array $blocks, PluginContext $context, string $language, ?array $item = null): array
    {
        $name = match ($item['type'] ?? null) {
            Schema::PERSON => Blocks\ProfileBlock::NAME,
            Schema::UNIT => Blocks\UnitBlock::NAME,
            default => null,
        };
        if ($item === null || $name === null) {
            return $blocks;
        }
        $found = false;
        foreach ($blocks as $i => $block) {
            if (is_array($block) && ($block['type'] ?? null) === $name) {
                $block['attrs'] = ['item' => $item['uuid']];
                $blocks[$i] = $block;
                $found = true;
            }
        }
        if (!$found && $context->settings()->get('auto_details') !== false) {
            array_unshift($blocks, ['type' => $name, 'v' => 1, 'attrs' => ['item' => $item['uuid']], 'children' => []]);
        }

        return $blocks;
    }

    /**
     * Hook theme.card_meta: a person's position on list cards.
     *
     * @param array<string, mixed> $vars
     */
    public function card(array $vars, PluginContext $context): string
    {
        $item = is_array($vars['item'] ?? null) ? $vars['item'] : [];
        if (($item['type'] ?? null) !== Schema::PERSON) {
            return '';
        }
        $position = PersonView::text(PersonView::fields($item), 'position');
        if ($position === '') {
            return '';
        }

        return '<p class="card-subtitle text-body-secondary small mb-2 directory-card-meta">' . htmlspecialchars($position, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . '</p>';
    }

    /**
     * Hook theme.head: the stylesheet for the organization chart and lists.
     *
     * @param array<string, mixed> $vars
     */
    public function head(array $vars, PluginContext $context): string
    {
        $href = $context->visitor()->url('/assets/ext/plugin-directory/' . rawurlencode($context->version()) . '/directory.css');

        return '<link rel="stylesheet" href="' . htmlspecialchars($href, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8') . '">';
    }

    /**
     * Filter api.content.resource: contact details the site hides are
     * removed from people for everyone but editors (holders of
     * content.view, whose representation carries "created_at").
     *
     * @param array<mixed> $resource
     *
     * @return array<mixed>
     */
    public function resource(array $resource, PluginContext $context, mixed $uuid = null): array
    {
        if (($resource['type'] ?? null) !== Schema::PERSON || array_key_exists('created_at', $resource)) {
            return $resource;
        }
        $hidden = Privacy::of($context)->hidden();
        if ($hidden === []) {
            return $resource;
        }
        $fields = PersonView::fields($resource);
        foreach ($hidden as $key) {
            unset($fields[$key]);
        }
        $resource['fields'] = (object) $fields;

        return $resource;
    }

    /** A site path as an address with the base path; other values unchanged. */
    public static function url(PluginContext $context, string $path): string
    {
        return str_starts_with($path, '/') && !str_starts_with($path, '//') ? $context->visitor()->url($path) : $path;
    }

    public static function language(PluginContext $context, mixed $language): string
    {
        $site = $context->site();

        return is_string($language) && in_array($language, $site->languages, true) ? $language : $site->defaultLanguage;
    }

    /**
     * @param array<string, int|string> $parameters
     */
    private static function t(PluginContext $context, string $language, string $key, array $parameters = []): string
    {
        return $context->translate($key, $parameters, $language);
    }
}
