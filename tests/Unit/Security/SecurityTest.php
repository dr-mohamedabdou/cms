<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Security;

use Cms\Contracts\Auth\Actor;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Security\ActorAuthorizer;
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
#[CoversClass(ActorAuthorizer::class)]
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

    public function testOnlyTheSystemActorIsAuthorizedBeforeRbac(): void
    {
        $context = new ActorContext();
        $authorizer = new ActorAuthorizer($context);
        self::assertFalse($authorizer->isAllowed('system.settings.manage'));
        self::assertTrue($context->runAs(Actor::system(), static fn(): bool => $authorizer->isAllowed('system.settings.manage')));
        self::assertSame('anonymous', $context->actor()->describe(), 'runAs restores the previous actor');

        $this->expectException(AuthorizationException::class);
        $authorizer->authorize('system.settings.manage');
    }
}
