<?php

declare(strict_types=1);

namespace Cms\Tests\Architecture;

use Cms\Contracts\Auth\PermissionCheckerInterface;
use Cms\Http\Routing\Router;
use Cms\Testing\Support\TestApplication;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Executable architecture rules (ADR-012). Layer dependencies are additionally
 * checked by deptrac (deptrac.yaml).
 */
#[CoversNothing]
final class ArchitectureTest extends TestCase
{
    /** Vendor namespaces the core may depend on. Adding one requires an ADR. */
    private const array ALLOWED_VENDOR_NAMESPACES = [
        'Psr\\',
        'BaconQrCode\\',
        'DI\\',
        'Nyholm\\Psr7\\',
        'Nyholm\\Psr7Server\\',
        'FastRoute\\',
        'Monolog\\',
        'Symfony\\Component\\Console\\',
        'Symfony\\Component\\HtmlSanitizer\\',
        'Symfony\\Component\\Mailer\\',
        'Symfony\\Component\\Mime\\',
        'Symfony\\Component\\Uid\\',
        'Twig\\',
    ];

    public function testEveryRouteDeclaresAPermission(): void
    {
        $routes = TestApplication::create()->make(Router::class)->routes();
        self::assertNotSame([], $routes);

        foreach ($routes as $route) {
            self::assertMatchesRegularExpression(
                '/^[a-z][a-z0-9_-]*(\.[a-z0-9_*-]+)*$/',
                $route->permission,
                sprintf('Route %s %s has no valid permission.', implode('|', $route->methods), $route->path),
            );
        }
    }

    public function testPublicRoutesAreAnExplicitDecision(): void
    {
        $public = [];
        foreach (TestApplication::create()->make(Router::class)->routes() as $route) {
            if ($route->permission === PermissionCheckerInterface::PUBLIC) {
                $public[] = implode('|', $route->methods) . ' ' . $route->path;
            }
        }

        // Update this list deliberately when adding a public endpoint.
        sort($public);
        self::assertSame([
            // Management API v1: authenticated by request signatures (or the pairing code), not by users.
            'DELETE /api/manage/v1/pairing',
            // The site's own vulnerability contact (RFC 9116, ADR-045).
            'GET /.well-known/security.txt',
            'GET /api/manage/v1/backups',
            'GET /api/manage/v1/health',
            'GET /api/manage/v1/identity',
            'GET /api/manage/v1/license',
            'GET /api/manage/v1/versions',
            'GET /api/v1/content/{type:[a-z][a-z0-9_]{0,63}}',
            'GET /api/v1/content/{type:[a-z][a-z0-9_]{0,63}}/by-path',
            'GET /api/v1/content/{type:[a-z][a-z0-9_]{0,63}}/{uuid:[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}}',
            'GET /api/v1/menus/{location:[a-z][a-z0-9_-]{0,63}}',
            'GET /api/v1/search',
            'GET /api/v1/site',
            'GET /api/v1/taxonomies/{taxonomy:[a-z][a-z0-9_]{0,63}}/terms',
            'GET /api/v1/types',
            'GET /install',
            'GET /invite/{token:[a-f0-9]{64}}',
            'GET /login',
            'GET /login/2fa',
            'GET /password/forgot',
            'GET /password/reset/{token:[a-f0-9]{64}}',
            'GET /robots.txt',
            'GET /sitemap.xml',
            'GET /sitemaps/{language:[a-z]{2,3}(?:-[a-z0-9]{2,8})?}-{page:[1-9][0-9]{0,5}}.xml',
            'GET|POST /',
            'GET|POST /{path:.+}',
            'POST /api/manage/v1/pairing',
            'POST /install',
            'POST /invite/{token:[a-f0-9]{64}}',
            'POST /login',
            'POST /login/2fa',
            'POST /logout',
            'POST /password/forgot',
            'POST /password/reset/{token:[a-f0-9]{64}}',
        ], $public);
    }

    public function testEverySourceFileDeclaresStrictTypes(): void
    {
        foreach ($this->phpFiles(dirname(__DIR__, 2) . '/src') as $file) {
            self::assertStringContainsString('declare(strict_types=1);', (string) file_get_contents($file), $file);
        }
    }

    public function testCoreOnlyDependsOnApprovedLibraries(): void
    {
        $violations = [];
        foreach ($this->phpFiles(dirname(__DIR__, 2) . '/src') as $file) {
            preg_match_all('/^use\s+(?:function\s+|const\s+)?([A-Za-z_\\\\][A-Za-z0-9_\\\\]*)/m', (string) file_get_contents($file), $m);
            foreach ($m[1] as $import) {
                $import = ltrim($import, '\\');
                if (!str_contains($import, '\\')) {
                    continue; // global classes such as PDO
                }
                if (str_starts_with($import, 'Cms\\Tests\\')) {
                    $violations[] = "$file imports test code $import";
                    continue;
                }
                if (str_starts_with($import, 'Cms\\')) {
                    continue;
                }
                $allowed = false;
                foreach (self::ALLOWED_VENDOR_NAMESPACES as $namespace) {
                    if (str_starts_with($import, $namespace)) {
                        $allowed = true;
                        break;
                    }
                }
                if (!$allowed) {
                    $violations[] = "$file imports $import";
                }
            }
        }

        self::assertSame([], $violations);
    }

    public function testNoMutableStaticState(): void
    {
        $violations = [];
        foreach ($this->classes() as $class) {
            foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_STATIC) as $property) {
                $id = $class . '::$' . $property->getName();
                if ($property->getDeclaringClass()->getName() === $class) {
                    $violations[] = $id;
                }
            }
        }

        self::assertSame([], $violations, 'Services must not keep static state; inject dependencies instead.');
    }

    public function testThePublicDirectoryContainsOnlyTheFrontControllerAndAssets(): void
    {
        $public = dirname(__DIR__, 2) . '/public';
        $phpFiles = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($public, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && preg_match('/\.(php\d?|phtml|phar|inc)$/i', $file->getFilename()) === 1) {
                $phpFiles[] = substr($file->getPathname(), strlen($public) + 1);
            }
        }

        self::assertSame(['index.php'], $phpFiles, 'Only the front controller may be executable in the web root.');
        self::assertFileExists($public . '/media/.htaccess', 'Uploads directory must disable script execution.');
    }

    public function testPrivateDirectoriesDenyWebAccess(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['', '/bootstrap', '/bin', '/config', '/database', '/extensions', '/resources', '/src', '/storage', '/tests', '/docs'] as $dir) {
            $file = $root . $dir . '/.htaccess';
            self::assertFileExists($file);
            self::assertStringContainsString('Require all denied', (string) file_get_contents($file), $file);
        }
    }

    /**
     * @return list<class-string>
     */
    private function classes(): array
    {
        $root = dirname(__DIR__, 2) . '/src/';
        $classes = [];
        foreach ($this->phpFiles($root) as $file) {
            $class = 'Cms\\' . str_replace(['/', '.php'], ['\\', ''], substr($file, strlen($root)));
            if (class_exists($class) || interface_exists($class) || trait_exists($class) || enum_exists($class)) {
                $classes[] = $class;
            }
        }

        return $classes;
    }

    /**
     * @return list<string>
     */
    private function phpFiles(string $dir): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $files[] = $file->getPathname();
            }
        }
        sort($files);

        return $files;
    }
}
