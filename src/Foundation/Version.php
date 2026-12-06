<?php

declare(strict_types=1);

namespace Cms\Foundation;

/**
 * Core product version (SemVer).
 */
final class Version
{
    public const string CORE = '0.1.0-dev';

    /** Minimum supported PHP version (see docs/DECISIONS.md ADR-002). */
    public const string MIN_PHP = '8.3.0';

    private function __construct() {}
}
