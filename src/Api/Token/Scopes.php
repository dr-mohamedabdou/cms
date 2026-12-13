<?php

declare(strict_types=1);

namespace Cms\Api\Token;

/**
 * Token scopes (API_DOCUMENTATION.md §2.1). A scope never grants anything by
 * itself: it caps the permissions of the token's user, so a token holds a
 * permission only when its user's roles and one of its scopes both allow it.
 */
final class Scopes
{
    public const string CONTENT_READ = 'content:read';
    public const string CONTENT_WRITE = 'content:write';
    public const string CONTENT_PUBLISH = 'content:publish';
    /** Add and change html blocks; with content:write (ADR-032). */
    public const string CONTENT_HTML = 'content:html';
    public const string MEDIA_READ = 'media:read';
    public const string MEDIA_WRITE = 'media:write';
    public const string TAXONOMY_WRITE = 'taxonomy:write';
    public const string MENUS_READ = 'menus:read';
    public const string USERS_READ = 'users:read';

    /** @var list<string> */
    public const array ALL = [
        self::CONTENT_READ,
        self::CONTENT_WRITE,
        self::CONTENT_PUBLISH,
        self::CONTENT_HTML,
        self::MEDIA_READ,
        self::MEDIA_WRITE,
        self::TAXONOMY_WRITE,
        self::MENUS_READ,
        self::USERS_READ,
    ];

    /** Permission patterns each scope lets through. */
    private const array PATTERNS = [
        self::CONTENT_READ => ['/^content\.view$/D'],
        self::CONTENT_WRITE => ['/^content\.view$/D', '/^content\.[a-z0-9_]+\.(create|edit_any|delete_own|delete_any)$/D'],
        self::CONTENT_PUBLISH => ['/^content\.view$/D', '/^content\.[a-z0-9_]+\.(publish_own|publish_any)$/D'],
        self::CONTENT_HTML => ['/^content\.html_raw$/D'],
        self::MEDIA_READ => ['/^media\.(view|private)$/D'],
        self::MEDIA_WRITE => ['/^media\.(view|upload|edit_any|delete)$/D'],
        self::TAXONOMY_WRITE => ['/^taxonomies\.manage$/D'],
        self::MENUS_READ => [],
        self::USERS_READ => ['/^users\.view$/D'],
    ];

    private function __construct() {}

    /**
     * @param list<string> $scopes
     */
    public static function permits(array $scopes, string $permission): bool
    {
        foreach ($scopes as $scope) {
            foreach (self::PATTERNS[$scope] ?? [] as $pattern) {
                if (preg_match($pattern, $permission) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Known scopes only, in canonical order.
     *
     * @param list<string> $scopes
     *
     * @return list<string>
     */
    public static function normalize(array $scopes): array
    {
        return array_values(array_intersect(self::ALL, $scopes));
    }

    /** The translation key of a scope's label. */
    public static function labelKey(string $scope): string
    {
        return 'api.scope.' . str_replace(':', '_', $scope);
    }
}
