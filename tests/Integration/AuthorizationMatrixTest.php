<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Api\ApiPermissions;
use Cms\Api\ApiSettings;
use Cms\Api\Token\ApiTokenService;
use Cms\Api\Token\Scopes;
use Cms\Auth\Rbac\CorePermissions;
use Cms\Auth\Rbac\RbacPermissionChecker;
use Cms\Auth\Rbac\SystemRoles;
use Cms\Auth\User\User;
use Cms\Content\ContentPermissions;
use Cms\Contracts\Auth\Actor;
use Cms\Http\Routing\Route;
use Cms\Http\Routing\Router;
use Cms\Media\MediaPermissions;
use Cms\Menus\MenuPermissions;
use Cms\Search\Rebuilder;
use Cms\Search\SearchServiceProvider;
use Cms\Security\ActorContext;
use Cms\Seo\SeoPermissions;
use Cms\Settings\SettingsService;
use Cms\Tests\Support\AuthTestCase;
use Cms\Theme\ThemePermissions;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Http\Message\ResponseInterface;

/**
 * Phase 4 exit criterion: every registered route, requested by every kind of
 * actor, is allowed or refused exactly as its declared permission says.
 *
 * A request counts as REFUSED when it is answered 401 or 403, or a browser is
 * sent to the sign-in page. Anything else (200, 303 elsewhere, 404 for the
 * closed installer, 410 for an unknown token, 422 for an empty form) means
 * the authorization layer let it through.
 */
#[CoversClass(RbacPermissionChecker::class)]
final class AuthorizationMatrixTest extends AuthTestCase
{
    /**
     * Default grants, written out independently of CorePermissions so that a
     * change to the defaults fails here and gets reviewed.
     *
     * @var array<string, list<string>>
     */
    private const array EXPECTED_GRANTS = [
        CorePermissions::ADMIN_ACCESS => [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR, SystemRoles::AUTHOR, SystemRoles::CONTRIBUTOR, SystemRoles::VIEWER],
        CorePermissions::USERS_VIEW => [SystemRoles::ADMINISTRATOR],
        CorePermissions::USERS_MANAGE => [SystemRoles::ADMINISTRATOR],
        CorePermissions::USERS_MANAGE_ROLES => [SystemRoles::ADMINISTRATOR],
        CorePermissions::ROLES_MANAGE => [],
        CorePermissions::SETTINGS_MANAGE => [SystemRoles::ADMINISTRATOR],
        CorePermissions::IDENTITY_MANAGE => [],
        CorePermissions::AUDIT_READ => [SystemRoles::ADMINISTRATOR],
        CorePermissions::LANGUAGES_MANAGE => [SystemRoles::ADMINISTRATOR],
    ];

    /**
     * Default grants of the content API permissions (ADR-029), written out
     * independently of ApiPermissions.
     *
     * @var array<string, list<string>>
     */
    private const array API_GRANTS = [
        ApiPermissions::TOKENS => [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR, SystemRoles::AUTHOR, SystemRoles::CONTRIBUTOR, SystemRoles::VIEWER],
    ];

    /**
     * Default grants of the global content permissions that guard routes
     * (ADR-025), written out independently of ContentPermissions.
     *
     * @var array<string, list<string>>
     */
    private const array CONTENT_GRANTS = [
        ContentPermissions::VIEW => [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR, SystemRoles::AUTHOR, SystemRoles::CONTRIBUTOR, SystemRoles::VIEWER],
        ContentPermissions::PURGE => [SystemRoles::ADMINISTRATOR],
        ContentPermissions::TAXONOMIES_MANAGE => [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR],
        ContentPermissions::TYPES_MANAGE => [SystemRoles::ADMINISTRATOR],
        ContentPermissions::TRANSFER => [SystemRoles::ADMINISTRATOR],
    ];

    /**
     * Default grants of the media permissions (ADR-026), written out
     * independently of MediaPermissions.
     *
     * @var array<string, list<string>>
     */
    private const array MEDIA_GRANTS = [
        MediaPermissions::VIEW => [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR, SystemRoles::AUTHOR, SystemRoles::CONTRIBUTOR, SystemRoles::VIEWER],
        MediaPermissions::UPLOAD => [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR, SystemRoles::AUTHOR, SystemRoles::CONTRIBUTOR],
        MediaPermissions::EDIT_ANY => [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR],
        MediaPermissions::DELETE => [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR],
        MediaPermissions::PRIVATE => [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR],
    ];

    /**
     * Default grants of the appearance and SEO permissions (ADR-027,
     * ADR-028), written out independently of ThemePermissions,
     * MenuPermissions and SeoPermissions.
     *
     * @var array<string, list<string>>
     */
    private const array APPEARANCE_GRANTS = [
        ThemePermissions::MANAGE => [SystemRoles::ADMINISTRATOR],
        MenuPermissions::MANAGE => [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR],
        MenuPermissions::WIDGETS => [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR],
        SeoPermissions::REDIRECTS => [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR],
    ];

    /**
     * Default grant of the search permission (ADR-034).
     *
     * @var array<string, list<string>>
     */
    private const array SEARCH_GRANTS = [
        Rebuilder::PERMISSION => [SystemRoles::ADMINISTRATOR],
    ];

    public function testEveryRouteAuthorizesEveryActorAsDeclared(): void
    {
        $actors = ['anonymous' => null, 'no roles' => $this->createUser('nobody@example.test')];
        foreach (array_keys(SystemRoles::definitions()) as $role) {
            $actors[$role] = $this->createUser($role . '@example.test', [$role], twoFactor: $role === SystemRoles::SUPER_ADMIN);
        }

        // API writes are off by default; the matrix checks authorization alone.
        $this->app->make(ActorContext::class)->runAs(Actor::system(), fn() => $this->app->make(SettingsService::class)->set(ApiSettings::NAMESPACE, 'write_enabled', true));

        $routes = $this->app->make(Router::class)->routes();
        self::assertNotEmpty($routes);
        $failures = [];
        $checked = 0;
        foreach ($routes as $route) {
            foreach ($route->methods as $method) {
                foreach ($actors as $name => $user) {
                    $expected = $this->allowed($route, $user === null ? null : $name);
                    $response = $this->request($method, $route, $user);
                    $refused = $this->refused($response);
                    if ($refused === $expected) {
                        $failures[] = sprintf('%-6s %-44s %-12s expected %s, got %d %s', $method, $route->path, $name, $expected ? 'ALLOWED' : 'REFUSED', $response->getStatusCode(), $response->getHeaderLine('Location'));
                    }
                    if ($response->getStatusCode() >= 500) {
                        $failures[] = sprintf('%-6s %-44s %-12s server error %d', $method, $route->path, $name, $response->getStatusCode());
                    }
                    ++$checked;
                }
            }
        }

        self::assertSame([], $failures, "Authorization matrix mismatches:\n" . implode("\n", $failures));
        self::assertGreaterThan(100, $checked);
    }

    public function testTheContentGrantsMatchTheDefinitions(): void
    {
        $defaults = [];
        foreach (ContentPermissions::definitions() as $definition) {
            $defaults[$definition->key] = $definition->defaultRoles;
        }
        foreach (self::CONTENT_GRANTS as $permission => $roles) {
            self::assertSame($roles, $defaults[$permission] ?? null, $permission);
        }
    }

    public function testTheMediaGrantsMatchTheDefinitions(): void
    {
        $defaults = [];
        foreach (MediaPermissions::definitions() as $definition) {
            $defaults[$definition->key] = $definition->defaultRoles;
        }
        self::assertSame(self::MEDIA_GRANTS, $defaults);
    }

    public function testTheAppearanceGrantsMatchTheDefinitions(): void
    {
        $defaults = [];
        foreach ([...ThemePermissions::definitions(), ...MenuPermissions::definitions(), ...SeoPermissions::definitions()] as $definition) {
            $defaults[$definition->key] = $definition->defaultRoles;
        }
        self::assertSame(self::APPEARANCE_GRANTS, $defaults);
    }

    public function testTheSearchGrantsMatchTheDefinitions(): void
    {
        $defaults = [];
        foreach ((new SearchServiceProvider())->permissions() as $definition) {
            $defaults[$definition->key] = $definition->defaultRoles;
        }
        self::assertSame(self::SEARCH_GRANTS, $defaults);
    }

    public function testTheExpectedGrantsCoverEveryCorePermission(): void
    {
        self::assertSame(
            array_map(static fn($d): string => $d->key, CorePermissions::definitions()),
            array_keys(self::EXPECTED_GRANTS),
        );
        foreach (CorePermissions::definitions() as $definition) {
            self::assertSame(self::EXPECTED_GRANTS[$definition->key], $definition->defaultRoles, $definition->key);
        }
    }

    /**
     * @param string|null $role null for anonymous, 'no roles' for a user without roles
     */
    private function allowed(Route $route, ?string $role): bool
    {
        return match ($route->permission) {
            Route::PUBLIC => true,
            Route::AUTHENTICATED => $role !== null,
            default => $role === SystemRoles::SUPER_ADMIN || in_array($role, self::EXPECTED_GRANTS[$route->permission] ?? self::CONTENT_GRANTS[$route->permission] ?? self::MEDIA_GRANTS[$route->permission] ?? self::APPEARANCE_GRANTS[$route->permission] ?? self::API_GRANTS[$route->permission] ?? self::SEARCH_GRANTS[$route->permission] ?? [], true),
        };
    }

    private function refused(ResponseInterface $response): bool
    {
        return in_array($response->getStatusCode(), [401, 403], true)
            || ($response->getStatusCode() === 303 && str_starts_with($response->getHeaderLine('Location'), '/login?next='));
    }

    private function request(string $method, Route $route, ?User $user): ResponseInterface
    {
        if (str_starts_with($route->path, '/api/')) {
            return $this->apiRequest($method, $route, $user);
        }
        $client = $this->client();
        $token = $user === null ? $client->startSession() : $this->signIn($client, $user);
        $path = self::fill($route->path);
        $request = $client->request($method, $path)->withHeader('Accept', 'text/html');
        if ($method !== 'GET') {
            $request = $request->withParsedBody(['_csrf' => $token]);
        }

        return $client->send($request);
    }

    /**
     * The content API takes no cookies: users call it with a token that has
     * every scope, so the user's roles alone decide.
     */
    private function apiRequest(string $method, Route $route, ?User $user): ResponseInterface
    {
        $client = $this->client();
        $request = $client->request($method, self::fill($route->path))->withHeader('Accept', 'application/json');
        if ($user !== null) {
            $tokens = $this->app->make(ApiTokenService::class);
            $created = $this->app->make(ActorContext::class)->runAs(Actor::system(), static fn(): array => $tokens->create($user, 'matrix', Scopes::ALL, null, []));
            $request = $request->withHeader('Authorization', 'Bearer ' . $created['secret']);
        }

        return $client->send($request);
    }

    /**
     * Replaces each {name} or {name:pattern} placeholder with a value that
     * matches the pattern but names nothing, so the router finds the route
     * (a refusal must come from authorization, not a 404) and no request
     * changes stored state.
     */
    private static function fill(string $path): string
    {
        $values = [
            'uuid' => '00000000-0000-4000-8000-000000000000',
            'slug' => 'nonexistent_role',
            'code' => 'zz',
            'token' => str_repeat('ab', 32),
            'type' => 'nonexistent_type',
            'key' => 'nonexistent_key',
            'report' => 'nonexistent_report',
            'revision' => '00000000-0000-4000-8000-000000000001',
            'variant' => 'thumb',
            'path' => 'nonexistent-page',
            'theme' => 'nonexistent-theme',
            'plugin' => 'nonexistent-plugin',
            'pack' => 'nonexistent-pack',
            'registry' => 'nonexistent-registry',
            'taxonomy' => 'nonexistent_taxonomy',
            'location' => 'nonexistent-location',
            'region' => 'nonexistent_region',
            'language' => 'en',
            'page' => '1',
        ];
        $result = '';
        $length = strlen($path);
        for ($i = 0; $i < $length; ++$i) {
            if ($path[$i] !== '{') {
                $result .= $path[$i];
                continue;
            }
            // Find the matching brace; patterns may contain quantifiers such as {8}.
            $depth = 0;
            for ($j = $i; $j < $length; ++$j) {
                $depth += match ($path[$j]) {
                    '{' => 1,
                    '}' => -1,
                    default => 0,
                };
                if ($depth === 0) {
                    break;
                }
            }
            $placeholder = substr($path, $i + 1, $j - $i - 1);
            [$name, $pattern] = array_pad(explode(':', $placeholder, 2), 2, '[^/]+');
            $value = $values[$name] ?? throw new \LogicException("No test value for the route placeholder {$name}.");
            self::assertMatchesRegularExpression('~^' . $pattern . '$~D', $value, "Test value for {$name} does not match the route pattern.");
            $result .= $value;
            $i = $j;
        }

        return $result;
    }
}
