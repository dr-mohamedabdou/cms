<?php

declare(strict_types=1);

namespace Cms\Contracts\Platform;

/**
 * Release 1: LocalLicenseProvider (offline signed license file).
 * Release 3: an online provider decorating it (ARCHITECTURE.md §7).
 */
interface LicenseProviderInterface
{
    /** The site's licence status. */
    public function status(): LicenseStatus;
}
