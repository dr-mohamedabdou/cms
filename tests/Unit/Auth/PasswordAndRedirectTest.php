<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Auth;

use Cms\Auth\Http\AuthPage;
use Cms\Auth\Password\PasswordHasher;
use Cms\Auth\Password\PasswordPolicy;
use Cms\Foundation\Paths;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(PasswordPolicy::class)]
#[CoversClass(PasswordHasher::class)]
#[CoversClass(AuthPage::class)]
final class PasswordAndRedirectTest extends TestCase
{
    /**
     * @return iterable<string, array{string, ?string}>
     */
    public static function passwords(): iterable
    {
        yield 'too short' => ['eleven char', 'password.too_short'];
        yield 'short multibyte' => ['كلمة مرور', 'password.too_short'];
        yield 'common' => ['Password1234', 'password.too_common'];
        yield 'repetitive' => ['aaaaaaaaaaaaaaaa', 'password.too_common'];
        yield 'contains email local part' => ['xx-nadia.k-2026!', 'password.contains_personal'];
        yield 'contains name' => ['I am Nadia Karim!!', 'password.contains_personal'];
        yield 'long passphrase' => ['quiet lantern orchard 42', null];
        yield 'arabic passphrase' => ['حديقة القمر الهادئة 42', null];
        yield 'too long' => [str_repeat('ab', 600), 'password.too_long'];
    }

    #[DataProvider('passwords')]
    public function testPolicy(string $password, ?string $expected): void
    {
        $root = dirname(__DIR__, 3);
        $policy = new PasswordPolicy(Paths::detect($root, $root . '/public', $root));

        self::assertSame($expected, $policy->problem($password, ['nadia.k@example.com', 'Nadia Karim']));
    }

    public function testHashesVerifyAndAreSalted(): void
    {
        $hasher = new PasswordHasher();
        $a = $hasher->hash('quiet lantern orchard 42');
        self::assertNotSame($a, $hasher->hash('quiet lantern orchard 42'));
        self::assertTrue($hasher->verify('quiet lantern orchard 42', $a));
        self::assertFalse($hasher->verify('quiet lantern orchard 43', $a));
        self::assertFalse($hasher->needsRehash($a));
        self::assertTrue($hasher->needsRehash(password_hash('x', PASSWORD_BCRYPT, ['cost' => 4])) || !defined('PASSWORD_ARGON2ID'));
        if (defined('PASSWORD_ARGON2ID')) {
            self::assertStringStartsWith('$argon2id$', $a);
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function redirects(): iterable
    {
        yield 'local path' => ['/admin', true];
        yield 'local path with query' => ['/account/2fa?x=1', true];
        yield 'protocol-relative' => ['//evil.example/', false];
        yield 'backslash trick' => ['/\\evil.example', false];
        yield 'absolute URL' => ['https://evil.example/', false];
        yield 'embedded scheme' => ['/redirect?to=https://evil.example', false];
        yield 'relative' => ['admin', false];
        yield 'javascript' => ['javascript:alert(1)', false];
        yield 'whitespace' => ["/admin\n", false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('redirects')]
    public function testOnlyLocalPathsAreRedirectTargets(string $path, bool $local): void
    {
        self::assertSame($local, AuthPage::isLocalPath($path));
    }
}
