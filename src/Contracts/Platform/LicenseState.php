<?php

declare(strict_types=1);

namespace Cms\Contracts\Platform;

/** The state of the site's licence. */
enum LicenseState: string
{
    /** No license installed: the community edition, fully functional (ADR-016). */
    case Community = 'community';
    case Valid = 'valid';
    case Expired = 'expired';
    case Invalid = 'invalid';
}
