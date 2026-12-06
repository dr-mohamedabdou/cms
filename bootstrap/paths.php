<?php

declare(strict_types=1);

use Cms\Foundation\Paths;

/*
 * Resolves the filesystem layout (ARCHITECTURE.md §5, §9; ADR-017).
 *
 *  - code root:   this checkout (src/, vendor/, resources/, database/)
 *  - site root:   CMS_SITE_ROOT environment variable, or the code root
 *  - public path: the directory of the front controller, or {site root}/public
 *
 * Operators with unusual hosting layouts may edit this file.
 */
return static function (string $codeRoot, ?string $publicPath = null): Paths {
    $siteRoot = getenv('CMS_SITE_ROOT');

    return Paths::detect($codeRoot, $publicPath, is_string($siteRoot) && $siteRoot !== '' ? $siteRoot : null);
};
