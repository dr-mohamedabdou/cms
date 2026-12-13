<?php

declare(strict_types=1);

namespace Cms\Extension\Integrity;

use Cms\Foundation\Paths;
use Cms\Health\CheckResult;
use Cms\Health\HealthCheckInterface;

/**
 * Reports the last weekly integrity check. Changed or missing core files
 * fail (they may be tampering); added core files and changed extensions
 * warn.
 *
 * @internal
 */
final readonly class IntegrityHealthCheck implements HealthCheckInterface
{
    public function __construct(private Paths $paths) {}

    public function name(): string
    {
        return 'integrity';
    }

    public function check(): CheckResult
    {
        $file = IntegrityTask::resultFile($this->paths);
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if (!is_array($data)) {
            return CheckResult::ok($this->name(), 'not_checked');
        }
        $at = is_string($data['checked_at'] ?? null) ? $data['checked_at'] : '';
        if (($data['manifest'] ?? false) !== true) {
            return CheckResult::ok($this->name(), 'no_manifest', ['date' => $at]);
        }
        $changed = is_int($data['core_changed'] ?? null) ? $data['core_changed'] : 0;
        $added = is_int($data['core_added'] ?? null) ? $data['core_added'] : 0;
        $extensions = is_array($data['extensions_changed'] ?? null) ? count($data['extensions_changed']) : 0;
        if ($changed > 0) {
            return CheckResult::fail($this->name(), 'core_changed', ['count' => $changed, 'date' => $at], $changed);
        }
        if ($added > 0 || $extensions > 0) {
            return CheckResult::warn($this->name(), 'changed', ['added' => $added, 'extensions' => $extensions, 'date' => $at], $added + $extensions);
        }

        return CheckResult::ok($this->name(), 'ok', ['date' => $at], 0);
    }
}
