<?php

declare(strict_types=1);

namespace Cms\Health\Check;

use Cms\Foundation\Application;
use Cms\Foundation\Environment;
use Cms\Health\CheckResult;
use Cms\Health\HealthCheckInterface;

/**
 * The PHP version, and PHP settings that are risky on a live site.
 *
 * @internal
 */
final readonly class PhpCheck implements HealthCheckInterface
{
    public function __construct(private Application $app) {}

    public function name(): string
    {
        return 'php';
    }

    public function check(): CheckResult
    {
        $version = PHP_VERSION;
        if ($this->app->environment() === Environment::Production && in_array(strtolower((string) ini_get('display_errors')), ['1', 'on', 'stdout', 'stderr'], true)) {
            return CheckResult::warn($this->name(), 'display_errors', ['version' => $version], $version);
        }

        return CheckResult::ok($this->name(), 'ok', ['version' => $version], $version);
    }
}
