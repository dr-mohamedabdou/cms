<?php

declare(strict_types=1);

namespace Cms\Extension\Integrity;

use Cms\Foundation\Paths;
use Cms\Scheduler\TaskRun;

/**
 * The weekly integrity check (ADR-030): hashes the core files and the
 * installed extensions and stores the counts for the health check, which
 * would be too slow to hash on every call.
 *
 * @internal
 */
final readonly class IntegrityTask
{
    public function __construct(private IntegrityChecker $checker, private Paths $paths) {}

    public function __invoke(TaskRun $run): string
    {
        $core = $this->checker->checkCore();
        $extensions = [];
        foreach ($this->checker->checkExtensions() as $extension) {
            if ($extension['status'] === 'modified' || $extension['status'] === 'missing') {
                $extensions[] = $extension['type'] . ':' . $extension['slug'];
            }
        }
        $result = [
            'checked_at' => $run->now->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'manifest' => $core['manifest'],
            'core_changed' => count($core['modified']) + count($core['missing']),
            'core_added' => count($core['added']),
            'extensions_changed' => $extensions,
        ];
        $file = self::resultFile($this->paths);
        $directory = dirname($file);
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \RuntimeException('The health directory cannot be created.');
        }
        if (@file_put_contents($file, json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new \RuntimeException('The integrity result cannot be written.');
        }

        return sprintf('%d core files changed, %d added, %d extensions changed', $result['core_changed'], $result['core_added'], count($extensions));
    }

    public static function resultFile(Paths $paths): string
    {
        return $paths->storage('health/integrity.json');
    }
}
