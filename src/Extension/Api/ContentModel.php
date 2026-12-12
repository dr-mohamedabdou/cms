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
     * @param array<string, mixed> $definition key, labels, hierarchical, routable, archive, url_base, supports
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
     * Removes the plugin's content types and taxonomies that hold no content.
     *
     * @return list<string> keys that were kept because content still uses them
     */
    public function removeUnused(): array;
}
