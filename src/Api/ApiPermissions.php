<?php

declare(strict_types=1);

namespace Cms\Api;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Contracts\Auth\PermissionDefinition;

/**
 * Permissions of the content REST API (ADR-029). What a token may do is
 * decided by its user's other permissions, capped by its scopes.
 */
final class ApiPermissions
{
    /** Create and revoke one's own personal access tokens. */
    public const string TOKENS = 'api.tokens';

    private function __construct() {}

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(
                self::TOKENS,
                ['en' => 'Create personal access tokens for the content API', 'ar' => 'إنشاء رموز وصول شخصية لواجهة برمجة المحتوى'],
                false,
                [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR, SystemRoles::AUTHOR, SystemRoles::CONTRIBUTOR, SystemRoles::VIEWER],
            ),
        ];
    }
}
