<?php

declare(strict_types=1);

namespace Cms\Extension\Api;

/**
 * Content types and taxonomies owned by the plugin (source "plugin:{slug}").
 * Use it from install() and upgrade(). Definitions take the same keys as the
 * content-model admin screens.
 *
 * @api
 */
interface ContentModel
{
    /**
     * Creates the content type, or updates it when the plugin already owns it.
     *
     * @param array<string, mixed> $definition key, name, name_plural, hierarchical, routable, has_archive,
     *                                         url_base (language => slug), supports, workflow
     *
     * @throws \Cms\Contracts\Validation\ValidationException
     */
    public function defineType(array $definition): void;

    /**
     * Creates the taxonomy, or updates it when the plugin already owns it.
     *
     * @param array<string, mixed> $definition key, name, hierarchical, content_types, url_base
     *
     * @throws \Cms\Contracts\Validation\ValidationException
     */
    public function defineTaxonomy(array $definition): void;

    /**
     * Creates the field group, or updates it when the plugin already owns it.
     * A plugin's field groups apply to its own content types only.
     *
     * @param array<string, mixed> $definition key, name, types, position, sort, fields
     *                                         (each: key, type, label, help, config, required, translatable, indexed)
     *
     * @throws \Cms\Contracts\Validation\ValidationException
     */
    public function defineFieldGroup(array $definition): void;

    /**
     * Removes the plugin's content types and taxonomies that hold no content,
     * and its field groups once none of their content types is left.
     *
     * @return list<string> keys that were kept because content still uses them
     */
    public function removeUnused(): array;
}
