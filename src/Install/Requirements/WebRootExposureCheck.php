<?php

declare(strict_types=1);

namespace Cms\Install\Requirements;

use Cms\Health\WebRoot\Exposure;
use Cms\Health\WebRoot\WebRootExposure;

/**
 * The installer's web-root requirement (SECURITY.md §2): the same detection
 * as the web-root health check (WebRootExposure), with the installer's
 * verdicts. A served or unprobed project inside the document root blocks
 * installation; one blocked by .htaccess is a warning.
 */
final readonly class WebRootExposureCheck
{
    public function __construct(private WebRootExposure $exposure) {}

    /**
     * @param string|null $publicUrl the URL visitors use, for the Host header
     * @param string|null $probeOrigin scheme://address:port of this server; null: no HTTP probe
     */
    public function check(?string $documentRoot, ?string $publicUrl, ?string $probeOrigin = null): RequirementResult
    {
        return match ($this->exposure->detect($documentRoot, $publicUrl, $probeOrigin)) {
            Exposure::Unknown => new RequirementResult('webroot', RequirementStatus::Warning, 'req.webroot', 'req.webroot.unknown'),
            Exposure::Outside => new RequirementResult('webroot', RequirementStatus::Pass, 'req.webroot', 'req.webroot.ok'),
            Exposure::Served => new RequirementResult('webroot', RequirementStatus::Fail, 'req.webroot', 'req.webroot.served'),
            Exposure::Blocked => new RequirementResult('webroot', RequirementStatus::Warning, 'req.webroot', 'req.webroot.blocked'),
            Exposure::Inside => new RequirementResult('webroot', RequirementStatus::Fail, 'req.webroot', 'req.webroot.inside'),
        };
    }
}
