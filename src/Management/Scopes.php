<?php

declare(strict_types=1);

namespace Cms\Management;

/**
 * Management API scopes (API_DOCUMENTATION.md §4.2). Release 1 serves only
 * `monitor`; the others can be granted for Release 3 but open nothing yet.
 *
 * @internal
 */
final class Scopes
{
    public const string MONITOR = 'monitor';

    /** @var list<string> */
    public const array ALL = [self::MONITOR, 'backups', 'updates', 'license', 'maintenance', 'users'];

    /** @var list<string> */
    public const array MODES = ['pull', 'push', 'both'];

    private function __construct() {}

    /**
     * The known scopes among $scopes, in canonical order.
     *
     * @param array<mixed> $scopes
     *
     * @return list<string>
     */
    public static function normalize(array $scopes): array
    {
        return array_values(array_filter(self::ALL, static fn(string $scope): bool => in_array($scope, $scopes, true)));
    }
}
