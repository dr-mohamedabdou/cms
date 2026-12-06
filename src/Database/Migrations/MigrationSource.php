<?php

declare(strict_types=1);

namespace Cms\Database\Migrations;

/**
 * A directory of migrations owned by one component: "core" or "plugin:{slug}".
 */
final readonly class MigrationSource
{
    public const string CORE = 'core';

    public function __construct(
        public string $name,
        public string $directory,
    ) {
        if (preg_match('/^(core|plugin:[a-z0-9][a-z0-9-]{0,62})$/D', $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid migration source name "%s".', $name));
        }
    }

    /**
     * @return array<string, string> migration name => file path, sorted by name
     */
    public function files(): array
    {
        if (!is_dir($this->directory)) {
            return [];
        }
        $files = [];
        foreach (glob($this->directory . '/*.php') ?: [] as $file) {
            $name = basename($file, '.php');
            if (preg_match('/^\d{4}_\d{2}_\d{2}_\d{6}_[a-z0-9_]+$/D', $name) !== 1) {
                throw new \UnexpectedValueException(sprintf(
                    'Migration file "%s" must be named YYYY_MM_DD_HHMMSS_description.php.',
                    basename($file),
                ));
            }
            $files[$name] = $file;
        }
        ksort($files, SORT_STRING);

        return $files;
    }
}
