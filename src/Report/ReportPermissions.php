<?php

declare(strict_types=1);

namespace Cms\Report;

/**
 * Report permissions (ADR-036). The audit report uses audit.read.
 */
final class ReportPermissions
{
    public const string CONTENT = 'reports.content';
    public const string USERS = 'reports.users';
    public const string AUDIT_EXPORT = 'audit.export';

    private function __construct() {}
}
