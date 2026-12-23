<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Install;

use Cms\Auth\Password\PasswordPolicy;
use Cms\Contracts\Validation\ValidationException;
use Cms\Foundation\Paths;
use Cms\Health\WebRoot\WebRootExposure;
use Cms\Install\InstallRequest;
use Cms\Install\Requirements\RequirementsChecker;
use Cms\Install\Requirements\RequirementStatus;
use Cms\Install\Requirements\WebRootExposureCheck;
use Cms\Testing\Support\TestApplication;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(InstallRequest::class)]
#[CoversClass(PasswordPolicy::class)]
#[CoversClass(RequirementsChecker::class)]
#[CoversClass(WebRootExposureCheck::class)]
#[CoversClass(WebRootExposure::class)]
final class InstallInputTest extends TestCase
{
    /**
     * @return array<string, mixed>
     */
    public static function validInput(): array
    {
        return [
            'db_host' => 'localhost', 'db_port' => '3306', 'db_name' => 'site_db', 'db_user' => 'site', 'db_password' => 'p@ss',
            'db_prefix' => 'cms_', 'site_name' => ' بوابة الوزارة ', 'base_url' => 'https://portal.example.gov/',
            'languages' => ['en', 'ar'], 'default_language' => 'ar', 'timezone' => 'Asia/Riyadh', 'environment' => 'production',
            'admin_email' => ' Admin@Portal.Example.gov ', 'admin_name' => 'مدير البوابة', 'admin_password' => 'correct horse battery staple',
        ];
    }

    public function testValidInputIsNormalized(): void
    {
        $request = InstallRequest::fromArray(self::validInput());

        self::assertSame('بوابة الوزارة', $request->siteName);
        self::assertSame('https://portal.example.gov', $request->baseUrl);
        self::assertSame(['ar', 'en'], $request->languages, 'The default language comes first');
        self::assertSame('site_db', $request->database->database);
        self::assertSame('p@ss', $request->database->password);
        self::assertSame('admin@portal.example.gov', $request->adminEmail);
        self::assertSame('مدير البوابة', $request->adminName);
    }

    public function testTheAdministratorPasswordIsCheckedAgainstThePolicy(): void
    {
        $policy = new PasswordPolicy(Paths::detect(dirname(__DIR__, 3), dirname(__DIR__, 3) . '/public', dirname(__DIR__, 3)));
        $cases = [
            'too short' => [['admin_password' => 'short-pw'], ['admin_password' => 'password.too_short']],
            'common' => [['admin_password' => 'password1234'], ['admin_password' => 'password.too_common']],
            'personal' => [['admin_password' => 'my-admin@portal-is-safe'], ['admin_password' => 'password.contains_personal']],
            'mismatch' => [['admin_password_confirmation' => 'something else entirely'], ['admin_password_confirmation' => 'password.error.mismatch']],
        ];
        foreach ($cases as $name => [$override, $expected]) {
            try {
                InstallRequest::fromArray($override + self::validInput(), $policy);
                self::fail('Expected a validation error: ' . $name);
            } catch (ValidationException $e) {
                self::assertSame($expected, $e->errors, $name);
            }
        }
        self::assertSame('correct horse battery staple', InstallRequest::fromArray(['admin_password_confirmation' => 'correct horse battery staple'] + self::validInput(), $policy)->adminPassword);
    }

    public function testAllErrorsAreReportedTogether(): void
    {
        $input = ['db_port' => '99999', 'db_prefix' => 'Bad-Prefix', 'base_url' => 'ftp://x', 'languages' => ['en'], 'default_language' => 'ar', 'environment' => 'testing'] + self::validInput();
        unset($input['db_name'], $input['site_name'], $input['admin_password']);
        $input['admin_email'] = 'not-an-email';

        try {
            InstallRequest::fromArray($input);
            self::fail('Expected validation errors');
        } catch (ValidationException $e) {
            self::assertSame([
                'db_port' => 'validation.port',
                'db_name' => 'validation.required',
                'db_prefix' => 'validation.prefix',
                'site_name' => 'validation.required',
                'base_url' => 'validation.url',
                'default_language' => 'validation.default_language',
                'environment' => 'validation.invalid',
                'admin_email' => 'validation.email',
                'admin_password' => 'validation.required',
            ], $e->errors);
        }
    }

    public function testDatabaseNamesCannotCarrySqlOrDsnSyntax(): void
    {
        $this->expectException(ValidationException::class);
        InstallRequest::fromArray(['db_name' => 'x;host=evil'] + self::validInput());
    }

    public function testWebRootExposureDetection(): void
    {
        $site = TestApplication::temporarySiteRoot();
        $paths = Paths::detect($site, $site . '/public', $site);
        $check = new WebRootExposureCheck(new WebRootExposure($paths));

        self::assertSame(RequirementStatus::Pass, $check->check($site . '/public', null)->status, 'Document root = public/');
        self::assertSame(RequirementStatus::Fail, $check->check($site, null)->status, 'Whole project inside the document root');
        self::assertSame(RequirementStatus::Fail, $check->check(dirname($site), null)->status, 'Project in a subfolder of the document root');
        self::assertSame(RequirementStatus::Warning, $check->check(null, null)->status, 'Unknown document root');
    }

    /**
     * Regression (security review SR-01): the probe used to fetch from the host a
     * visitor sent, so anyone could make an uninstalled site request another
     * server, or answer the probe from their own server.
     */
    public function testTheWebRootProbeOnlyConnectsToThisServer(): void
    {
        $site = TestApplication::temporarySiteRoot();
        $paths = Paths::detect($site, $site . '/public', $site);
        $check = new WebRootExposureCheck(new WebRootExposure($paths));
        $port = self::freePort();
        $server = proc_open([PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $site], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        self::assertIsResource($server);
        try {
            for ($i = 0; $i < 50 && @fsockopen('127.0.0.1', $port) === false; ++$i) {
                usleep(100000);
            }
            // The whole project is served and the built-in server ignores .htaccess: storage/ is downloadable.
            $result = $check->check($site, 'http://attacker.invalid:9', 'http://127.0.0.1:' . $port);
            self::assertSame(RequirementStatus::Fail, $result->status);
            self::assertSame('req.webroot.served', $result->message, 'The probe reached this server, not the host the visitor sent');

            $unprobed = $check->check($site, 'http://127.0.0.1:' . $port, null);
            self::assertSame('req.webroot.inside', $unprobed->message, 'Without this server\'s own address there is no HTTP probe at all');
            self::assertSame('req.webroot.inside', $check->check($site, 'http://127.0.0.1:' . $port, 'http://example.com:80')->message, 'Only an IP address is accepted as the origin');
        } finally {
            proc_terminate($server);
            proc_close($server);
        }
        self::assertSame([], glob($site . '/storage/tmp/exposure-probe-*') ?: [], 'The probe file is removed');
    }

    public function testRequirementsPassOnThisServer(): void
    {
        $site = TestApplication::temporarySiteRoot();
        $checker = new RequirementsChecker($paths = Paths::detect(dirname(__DIR__, 3), $site . '/public', $site), new WebRootExposureCheck(new WebRootExposure($paths)));
        $results = $checker->check($site . '/public');

        self::assertTrue(RequirementsChecker::passes($results), implode("\n", array_map(static fn($r): string => $r->id . ': ' . $r->status->value, $results)));
        self::assertContains('writable:config', array_map(static fn($r): string => $r->id, $results));
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertIsResource($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, strrpos($name, ':') + 1);
    }
}
