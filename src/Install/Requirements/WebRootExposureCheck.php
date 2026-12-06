<?php

declare(strict_types=1);

namespace Cms\Install\Requirements;

use Cms\Foundation\Paths;

/**
 * Detects the most dangerous shared-hosting mistake: uploading the whole project
 * into the web root, which would expose config/, storage/ and src/ (SECURITY.md §2).
 *
 * 1. Filesystem: is the site root or code root inside the document root?
 * 2. HTTP (when 1 is true and a URL is known): plant a random probe file in
 *    storage/tmp and try to fetch it. Fail if it is served; warn if the deny-all
 *    .htaccess blocked it (still unsafe if the server ignores .htaccess).
 */
final readonly class WebRootExposureCheck
{
    public function __construct(private Paths $paths) {}

    public function check(?string $documentRoot, ?string $publicUrl): RequirementResult
    {
        $docRoot = $documentRoot !== null && $documentRoot !== '' ? realpath($documentRoot) : false;
        if ($docRoot === false) {
            return new RequirementResult('webroot', RequirementStatus::Warning, 'req.webroot', 'req.webroot.unknown');
        }

        $exposedRoot = null;
        foreach ([$this->paths->siteRoot, $this->paths->codeRoot] as $root) {
            $real = realpath($root);
            if ($real !== false && self::isInside($real, $docRoot)) {
                $exposedRoot = $real;
                break;
            }
        }
        if ($exposedRoot === null) {
            return new RequirementResult('webroot', RequirementStatus::Pass, 'req.webroot', 'req.webroot.ok');
        }

        $probed = $publicUrl !== null ? $this->probe($exposedRoot, $docRoot, $publicUrl) : null;

        return match ($probed) {
            'served' => new RequirementResult('webroot', RequirementStatus::Fail, 'req.webroot', 'req.webroot.served'),
            'blocked' => new RequirementResult('webroot', RequirementStatus::Warning, 'req.webroot', 'req.webroot.blocked'),
            default => new RequirementResult('webroot', RequirementStatus::Fail, 'req.webroot', 'req.webroot.inside'),
        };
    }

    /**
     * @return 'served'|'blocked'|null null when the probe could not be performed
     */
    private function probe(string $exposedRoot, string $docRoot, string $publicUrl): ?string
    {
        $storage = realpath($this->paths->storage());
        $parts = parse_url($publicUrl);
        if ($storage === false || !self::isInside($storage, $docRoot) || $parts === false || !isset($parts['scheme'], $parts['host'])) {
            return null;
        }
        $dir = $storage . '/tmp';
        if (!is_dir($dir) && !@mkdir($dir, 0775, true)) {
            return null;
        }
        $token = bin2hex(random_bytes(16));
        $file = $dir . '/exposure-probe-' . $token . '.txt';
        if (file_put_contents($file, $token) === false) {
            return null;
        }

        try {
            $port = isset($parts['port']) ? ':' . $parts['port'] : '';
            $url = $parts['scheme'] . '://' . $parts['host'] . $port . '/' . ltrim(substr($file, strlen($docRoot)), '/');
            $context = stream_context_create(['http' => ['timeout' => 3, 'ignore_errors' => true, 'follow_location' => 0]]);
            $body = @file_get_contents($url, false, $context);
            if ($body === false) {
                return null;
            }

            return str_contains($body, $token) ? 'served' : 'blocked';
        } finally {
            @unlink($file);
        }
    }

    private static function isInside(string $path, string $parent): bool
    {
        return $path === $parent || str_starts_with($path . '/', rtrim($parent, '/') . '/');
    }
}
