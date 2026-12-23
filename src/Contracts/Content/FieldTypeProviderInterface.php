<?php

declare(strict_types=1);

namespace Cms\Contracts\Content;

/**
 * Implemented by service providers that add field types.
 */
interface FieldTypeProviderInterface
{
    /**
     * The field types this provider adds.
     *
     * @return list<class-string<FieldTypeInterface>> built by the container
     */
    public function fieldTypes(): array;
}
