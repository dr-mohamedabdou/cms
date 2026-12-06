<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Security;

use Cms\Auth\Http\AuthPage;
use Cms\Contracts\Auth\PermissionDefinition;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Identifier;
use Cms\Http\Routing\Route;
use Cms\Settings\SettingDefinition;
use Cms\Settings\SettingType;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Regression test: in PCRE, "$" also matches before a final newline, so
 * anchored validation patterns must use the D modifier (found in Phase 4,
 * where "/admin\n" passed the redirect check).
 */
#[CoversNothing]
final class TrailingNewlineTest extends TestCase
{
    public function testValidatorsRejectATrailingNewline(): void
    {
        self::assertFalse(AuthPage::isLocalPath("/admin\n"));
        $this->assertRejected(static fn() => Identifier::assertValid("users\n"));
        $this->assertRejected(static fn() => new PermissionDefinition("users.view\n", []));
        $this->assertRejected(static fn() => new Route(['GET'], '/x', 'Handler', "public\n"));
        $this->assertRejected(static fn() => (new SettingDefinition('core.site', 'default_language', SettingType::LanguageCode))->normalize("en\n"));
        $this->assertRejected(static fn() => (new SettingDefinition('core.site', 'theme', SettingType::Slug))->normalize("default\n"));

        self::assertSame('users', Identifier::assertValid('users'), 'Valid values still pass');
        self::assertSame('en', (new SettingDefinition('core.site', 'default_language', SettingType::LanguageCode))->normalize('en'));
    }

    private function assertRejected(callable $callback): void
    {
        try {
            $callback();
            self::fail('Expected the value to be rejected');
        } catch (\InvalidArgumentException|ValidationException|\Cms\Database\DatabaseException) {
            $this->addToAssertionCount(1);
        }
    }
}
