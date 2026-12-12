<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Api;

use Cms\Api\Token\IpRanges;
use Cms\Api\Token\Scopes;
use Cms\Contracts\Auth\Actor;
use Cms\Security\ActorContext;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Scopes::class)]
#[CoversClass(IpRanges::class)]
#[CoversClass(ActorContext::class)]
final class TokenRulesTest extends TestCase
{
    public function testScopesLetOnlyTheirPermissionsThrough(): void
    {
        self::assertTrue(Scopes::permits(['content:read'], 'content.view'));
        self::assertFalse(Scopes::permits(['content:read'], 'content.page.create'));
        self::assertTrue(Scopes::permits(['content:write'], 'content.page.create'));
        self::assertTrue(Scopes::permits(['content:write'], 'content.news_item.delete_own'));
        self::assertFalse(Scopes::permits(['content:write'], 'content.page.publish_any'));
        self::assertTrue(Scopes::permits(['content:publish'], 'content.page.publish_own'));
        self::assertFalse(Scopes::permits(['content:write'], 'content.purge'));
        self::assertTrue(Scopes::permits(['media:write'], 'media.upload'));
        self::assertFalse(Scopes::permits(['media:read'], 'media.upload'));
        self::assertTrue(Scopes::permits(['users:read'], 'users.view'));
        self::assertFalse(Scopes::permits(Scopes::ALL, 'users.manage'));
        self::assertFalse(Scopes::permits(Scopes::ALL, 'system.settings.manage'));
        self::assertFalse(Scopes::permits(Scopes::ALL, 'extensions.manage'));
        self::assertFalse(Scopes::permits(Scopes::ALL, 'api.tokens'), 'A token cannot mint tokens.');
        self::assertFalse(Scopes::permits(['menus:read'], 'menus.manage'));
        self::assertFalse(Scopes::permits(['content:write'], "content.page.create\n"));
        self::assertSame(['content:read', 'media:read'], Scopes::normalize(['media:read', 'bogus', 'content:read']));
    }

    public function testIpRanges(): void
    {
        self::assertTrue(IpRanges::isValid('203.0.113.7'));
        self::assertTrue(IpRanges::isValid('203.0.113.0/24'));
        self::assertTrue(IpRanges::isValid('2001:db8::/32'));
        self::assertFalse(IpRanges::isValid('203.0.113.0/33'));
        self::assertFalse(IpRanges::isValid('example.com'));
        self::assertFalse(IpRanges::isValid('1.2.3.4/24/1'));

        self::assertTrue(IpRanges::contains([], null), 'No list allows any address.');
        self::assertTrue(IpRanges::contains(['203.0.113.0/24'], '203.0.113.200'));
        self::assertFalse(IpRanges::contains(['203.0.113.0/24'], '203.0.114.1'));
        self::assertTrue(IpRanges::contains(['10.0.0.0/9'], '10.127.255.255'));
        self::assertFalse(IpRanges::contains(['10.0.0.0/9'], '10.128.0.0'));
        self::assertTrue(IpRanges::contains(['2001:db8::/32'], '2001:db8:1::5'));
        self::assertFalse(IpRanges::contains(['2001:db8::/32'], '203.0.113.1'));
        self::assertFalse(IpRanges::contains(['203.0.113.0/24'], null));
    }

    public function testTheCeilingIsDroppedWithTheActor(): void
    {
        $actors = new ActorContext();
        $actors->setRestricted(Actor::user('00000000-0000-4000-8000-000000000001'), static fn(string $p): bool => $p === 'content.view');
        self::assertTrue($actors->permits('content.view'));
        self::assertFalse($actors->permits('users.manage'));

        self::assertTrue($actors->runAs(Actor::system(), static fn(): bool => $actors->permits('users.manage')));
        self::assertFalse($actors->permits('users.manage'), 'runAs restores the ceiling.');

        $actors->set(Actor::anonymous());
        self::assertTrue($actors->permits('users.manage'));
    }
}
