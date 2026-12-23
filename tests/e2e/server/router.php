<?php

declare(strict_types=1);

/*
 * Router for PHP's built-in server in end-to-end tests: serves existing files
 * under public/ as they are and sends everything else to the front
 * controller, as Apache's rewrite rules do. Development only.
 */
$public = dirname(__DIR__, 3) . '/public';
$uri = $_SERVER['REQUEST_URI'] ?? '/';
$path = parse_url(is_string($uri) ? $uri : '/', PHP_URL_PATH);
if (is_string($path) && $path !== '/' && !str_contains($path, '..') && is_file($public . $path) && !str_ends_with($path, '.php')) {
    return false;
}
// The site's own public directory (CMS_SITE_ROOT), where plugins publish their assets.
$site = getenv('CMS_SITE_ROOT');
if (is_string($site) && $site !== '' && is_string($path) && str_starts_with($path, '/assets/ext/') && !str_contains($path, '..') && is_file($site . '/public' . $path) && preg_match('/\.(css|js|svg|png|jpg|webp|woff2?)$/D', $path) === 1) {
    $types = ['css' => 'text/css', 'js' => 'text/javascript', 'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'webp' => 'image/webp', 'woff' => 'font/woff', 'woff2' => 'font/woff2'];
    header('Content-Type: ' . $types[pathinfo($path, PATHINFO_EXTENSION)]);
    readfile($site . '/public' . $path);

    return true;
}

require $public . '/index.php';
