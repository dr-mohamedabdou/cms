<?php

declare(strict_types=1);

/*
 * Front controller: the only PHP file exposed to the web.
 *
 * Split cPanel layout (INSTALLATION.md §2B): place a "cms-root.php" next to this
 * file returning the absolute path of the CMS code root.
 */

$codeRoot = is_file(__DIR__ . '/cms-root.php') ? require __DIR__ . '/cms-root.php' : dirname(__DIR__);
$factory = is_string($codeRoot) && is_file($codeRoot . '/bootstrap/app.php') ? require $codeRoot . '/bootstrap/app.php' : null;
$app = $factory instanceof Closure ? $factory(__DIR__) : null;

if (!$app instanceof Cms\Foundation\Application) {
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'CMS code root not found. Check cms-root.php.';
    exit(1);
}

$app->registerErrorHandlers();
$app->make(Cms\Http\HttpKernel::class)->run();
