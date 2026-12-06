<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Security;

use Cms\Contracts\Auth\Actor;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Http\Csrf\DoubleSubmitCsrf;
use Cms\Security\ActorAuthorizer;
use Cms\Security\ActorContext;
use Cms\Security\Crypto\AppKey;
use Cms\Security\Crypto\CryptoException;
use Cms\Security\Crypto\Encrypter;
use Cms\Security\Crypto\Keyring;
use Nyholm\Psr7\Response;
use Nyholm\Psr7\ServerRequest;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AppKey::class)]
#[CoversClass(Encrypter::class)]
#[CoversClass(Keyring::class)]
#[CoversClass(ActorAuthorizer::class)]
#[CoversClass(ActorContext::class)]
#[CoversClass(DoubleSubmitCsrf::class)]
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

    public function testDoubleSubmitCsrfRequiresMatchingCookieAndField(): void
    {
        $csrf = new DoubleSubmitCsrf();
        $request = new ServerRequest('POST', 'https://example.com/install');
        $token = $csrf->token($request);
        self::assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $token);

        $cookie = $csrf->withCookie(new Response(), $request, $token)->getHeaderLine('Set-Cookie');
        self::assertStringStartsWith('__Host-cms_csrf=' . $token, $cookie);
        self::assertStringContainsString('HttpOnly; SameSite=Strict; Secure', $cookie);

        $withCookie = $request->withCookieParams(['__Host-cms_csrf' => $token]);
        self::assertTrue($csrf->isValid($withCookie->withParsedBody(['_csrf' => $token])));
        self::assertFalse($csrf->isValid($withCookie->withParsedBody(['_csrf' => str_repeat('0', 64)])));
        self::assertFalse($csrf->isValid($withCookie->withParsedBody([])));
        self::assertFalse($csrf->isValid($request->withParsedBody(['_csrf' => $token])));
        self::assertSame($token, $csrf->token($withCookie), 'An existing valid cookie token is reused');
    }
}
