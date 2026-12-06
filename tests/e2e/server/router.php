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

require $public . '/index.php';
