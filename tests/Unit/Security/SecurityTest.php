<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Security;

use Cms\Auth\Rbac\RbacAuthorizer;
use Cms\Auth\User\UserRepository;
use Cms\Contracts\Auth\Actor;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Database\Connection;
use Cms\Database\DatabaseConfig;
use Cms\Foundation\Clock\FrozenClock;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Security\ActorContext;
use Cms\Security\Crypto\AppKey;
use Cms\Security\Crypto\CryptoException;
use Cms\Security\Crypto\Encrypter;
use Cms\Security\Crypto\Keyring;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AppKey::class)]
#[CoversClass(Encrypter::class)]
#[CoversClass(Keyring::class)]
#[CoversClass(RbacAuthorizer::class)]
#[CoversClass(ActorContext::class)]
final class SecurityTest extends TestCase
{
    public function testAppKeyRoundTripsAndNeverPrintsItsValue(): void
    {
        $key = AppKey::generate();
        self::assertSame($key->bytes(), AppKey::fromString($key->toString())->bytes());
        self::assertStringNotContainsString(base64_encode($key->bytes()), print_r($key, true));
        self::assertNotSame($key->derive('a'), $key->derive('b'));

        $this->expectException(CryptoException::class);
        AppKey::fromString('base64:' . base64_encode('short'));
    }

    public function testEncryptionIsAuthenticatedAndRandomized(): void
    {
        $encrypter = new Encrypter(new Keyring(AppKey::generate()));
        $a = $encrypter->encrypt('secret ✓');
        self::assertNotSame($a, $encrypter->encrypt('secret ✓'));
        self::assertSame('secret ✓', $encrypter->decrypt($a));

        $tampered = $a;
        $tampered[strlen($tampered) - 1] = chr(ord($tampered[strlen($tampered) - 1]) ^ 1);
        $this->expectException(CryptoException::class);
        $encrypter->decrypt($tampered);
    }

    public function testRotatedKeysStillDecryptOldValues(): void
    {
        $old = AppKey::generate();
        $ciphertext = (new Encrypter(new Keyring($old)))->encrypt('value');

        $rotated = new Encrypter(new Keyring(AppKey::generate(), [$old]));
        self::assertSame('value', $rotated->decrypt($ciphertext));
        self::assertTrue($rotated->needsReencryption($ciphertext));
        self::assertFalse($rotated->needsReencryption($rotated->encrypt('value')));

        $this->expectException(CryptoException::class);
        (new Encrypter(new Keyring(AppKey::generate())))->decrypt($ciphertext);
    }

    public function testTheSystemActorIsAllowedAndAnonymousDeniedWithoutTouchingTheDatabase(): void
    {
        $context = new ActorContext();
        // The connection is lazy and points nowhere: neither actor may need it.
        $users = new UserRepository(new Connection(new DatabaseConfig('127.0.0.1', 1, 'none', 'none', '', 'x_')), new IdGenerator(), new FrozenClock('2026-12-07 00:00:00'));
        $authorizer = new RbacAuthorizer($context, $users);
        self::assertFalse($authorizer->isAllowed('system.settings.manage'));
        self::assertTrue($context->runAs(Actor::system(), static fn(): bool => $authorizer->isAllowed('system.settings.manage')) === true);
        self::assertSame('anonymous', $context->actor()->describe(), 'runAs restores the previous actor');

        $this->expectException(AuthorizationException::class);
        $authorizer->authorize('system.settings.manage');
    }
}
