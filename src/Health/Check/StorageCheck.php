<?php

declare(strict_types=1);

namespace Cms\Health\Check;

use Cms\Foundation\Paths;
use Cms\Health\CheckResult;
use Cms\Health\HealthCheckInterface;

/**
 * The directories the CMS writes to.
 *
 * @internal
 */
final readonly class StorageCheck implements HealthCheckInterface
{
    public function __construct(private Paths $paths) {}

    public function name(): string
    {
        return 'storage';
    }

    public function check(): CheckResult
    {
        $failed = [];
        foreach (['storage' => $this->paths->storage(), 'logs' => $this->paths->logs(), 'cache' => $this->paths->cache(), 'media' => $this->paths->media()] as $label => $directory) {
            if (!is_dir($directory) || !is_writable($directory)) {
                $failed[] = $label;
            }
        }

        return $failed === []
            ? CheckResult::ok($this->name(), 'ok')
            : CheckResult::fail($this->name(), 'not_writable', ['directories' => implode(', ', $failed)], implode(',', $failed));
    }
}
