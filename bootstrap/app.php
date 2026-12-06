<?php

declare(strict_types=1);

use Cms\Bootstrap\AppFactory;
use Cms\Foundation\Application;
use Cms\Foundation\Paths;

/*
 * Returns a factory that builds the Application. Used by public/index.php and bin/cms.
 */
return static function (?string $publicPath = null): Application {
    $fail = static function (string $message): never {
        if (PHP_SAPI === 'cli') {
            fwrite(STDERR, $message . PHP_EOL);
        } else {
            http_response_code(500);
            header('Content-Type: text/plain; charset=utf-8');
            echo $message;
        }
        exit(1);
    };

    if (version_compare(PHP_VERSION, '8.3.0', '<')) {
        $fail('PHP 8.3 or newer is required.');
    }

    $codeRoot = dirname(__DIR__);
    if (!is_file($codeRoot . '/vendor/autoload.php')) {
        $fail('Dependencies are missing. Run "composer install" or use a release package.');
    }
    require_once $codeRoot . '/vendor/autoload.php';

    $resolvePaths = require __DIR__ . '/paths.php';
    $paths = $resolvePaths instanceof Closure ? $resolvePaths($codeRoot, $publicPath) : null;
    if (!$paths instanceof Paths) {
        $fail('bootstrap/paths.php must return a closure that returns ' . Paths::class . '.');
    }

    return AppFactory::create($paths);
};
