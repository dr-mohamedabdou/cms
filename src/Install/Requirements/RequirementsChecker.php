<?php

declare(strict_types=1);

namespace Cms\Install\Requirements;

use Cms\Foundation\Paths;
use Cms\Foundation\Version;

/**
 * Server requirements (INSTALLATION.md §1). Any Fail blocks installation.
 */
final readonly class RequirementsChecker
{
    public const array REQUIRED_EXTENSIONS = ['pdo_mysql', 'mbstring', 'intl', 'sodium', 'openssl', 'fileinfo', 'json', 'ctype', 'zip', 'zlib'];

    public function __construct(private Paths $paths, private WebRootExposureCheck $exposure) {}

    /**
     * @param string|null $documentRoot the web server document root, when known
     * @param string|null $baseUrl URL of the public directory, used for the HTTP exposure probe
     * @param string|null $probeOrigin scheme://address:port of this server, which the probe connects to
     *
     * @return list<RequirementResult>
     */
    public function check(?string $documentRoot = null, ?string $baseUrl = null, ?string $probeOrigin = null): array
    {
        $results = [];
        $results[] = version_compare(PHP_VERSION, Version::MIN_PHP, '>=')
            ? new RequirementResult('php', RequirementStatus::Pass, 'req.php', 'req.php.ok', ['version' => PHP_VERSION])
            : new RequirementResult('php', RequirementStatus::Fail, 'req.php', 'req.php.too_old', ['version' => PHP_VERSION, 'required' => Version::MIN_PHP]);

        foreach (self::REQUIRED_EXTENSIONS as $extension) {
            $results[] = $this->extension($extension);
        }
        $results[] = extension_loaded('gd') || extension_loaded('imagick')
            ? new RequirementResult('ext:image', RequirementStatus::Pass, 'req.ext', 'req.ext.ok', ['extension' => 'gd/imagick'])
            : new RequirementResult('ext:image', RequirementStatus::Fail, 'req.ext', 'req.ext.missing', ['extension' => 'gd/imagick']);

        foreach ([$this->paths->config(), $this->paths->storage(), $this->paths->cache(), $this->paths->logs(), $this->paths->media()] as $dir) {
            $results[] = $this->writable($dir);
        }

        $results[] = $this->exposure->check($documentRoot, $baseUrl, $probeOrigin);

        return $results;
    }

    /**
     * @param list<RequirementResult> $results
     */
    public static function passes(array $results): bool
    {
        foreach ($results as $result) {
            if ($result->status === RequirementStatus::Fail) {
                return false;
            }
        }

        return true;
    }

    private function extension(string $name): RequirementResult
    {
        return extension_loaded($name)
            ? new RequirementResult('ext:' . $name, RequirementStatus::Pass, 'req.ext', 'req.ext.ok', ['extension' => $name])
            : new RequirementResult('ext:' . $name, RequirementStatus::Fail, 'req.ext', 'req.ext.missing', ['extension' => $name]);
    }

    private function writable(string $dir): RequirementResult
    {
        $relative = $this->relative($dir);
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }

        return is_dir($dir) && is_writable($dir)
            ? new RequirementResult('writable:' . $relative, RequirementStatus::Pass, 'req.writable', 'req.writable.ok', ['path' => $relative])
            : new RequirementResult('writable:' . $relative, RequirementStatus::Fail, 'req.writable', 'req.writable.no', ['path' => $relative]);
    }

    private function relative(string $dir): string
    {
        $root = rtrim($this->paths->siteRoot, '/') . '/';

        return str_starts_with($dir, $root) ? substr($dir, strlen($root)) : $dir;
    }
}
