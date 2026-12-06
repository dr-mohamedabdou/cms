<?php

declare(strict_types=1);

namespace Cms\Content;

use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;

/**
 * The content engine (Phase 6, ADR-025).
 */
final class ContentServiceProvider implements ServiceProviderInterface, PermissionProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function permissions(): array
    {
        return ContentPermissions::definitions();
    }
}
