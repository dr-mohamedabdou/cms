<?php

declare(strict_types=1);

return [
    // Full-page cache for anonymous visitors (ADR-027): files in storage/cache/pages.
    'page' => [
        'enabled' => true,
        // Seconds a cached page is served; any content, menu, theme or settings change clears the cache sooner.
        'ttl' => 3600,
    ],
];
