<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Auth;

use Cms\Auth\Totp\Base32;
use Cms\Auth\Totp\RecoveryCodes;
use Cms\Auth\Totp\Totp;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(Totp::class)]
#[CoversClass(Base32::class)]
#[CoversClass(RecoveryCodes::class)]
final class TotpTest extends TestCase
{
    private const string RFC_SECRET = '12345678901234567890';

    /**
     * RFC 6238 Appendix B, SHA-1 column (8 digits).
     *
     * @return iterable<string, array{int, string}>
     */
    public static function rfc6238(): iterable
    {
        yield '59' => [59, '94287082'];
        yield '1111111109' => [1111111109, '07081804'];
        yield '1111111111' => [1111111111, '14050471'];
        yield '1234567890' => [1234567890, '89005924'];
        yield '2000000000' => [2000000000, '69279037'];
        yield '20000000000' => [20000000000, '65353130'];
    }

    #[DataProvider('rfc6238')]
    public function testRfc6238Vectors(int $time, string $expected): void
    {
        self::assertSame($expected, Totp::code(self::RFC_SECRET, Totp::step($time), 8));
        self::assertSame(substr($expected, -6), Totp::code(self::RFC_SECRET, Totp::step($time)), '6 digits are the last 6 of the same value');
    }

    /**
     * RFC 4648 §10 test vectors.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function rfc4648(): iterable
    {
        yield 'empty' => ['', ''];
        yield 'f' => ['f', 'MY'];
        yield 'fo' => ['fo', 'MZXQ'];
        yield 'foo' => ['foo', 'MZXW6'];
        yield 'foob' => ['foob', 'MZXW6YQ'];
        yield 'fooba' => ['fooba', 'MZXW6YTB'];
        yield 'foobar' => ['foobar', 'MZXW6YTBOI'];
    }

    #[DataProvider('rfc4648')]
    public function testBase32RoundTrips(string $plain, string $encoded): void
    {
        self::assertSame($encoded, Base32::encode($plain));
        self::assertSame($plain, Base32::decode($encoded));
        self::assertSame($plain, Base32::decode(strtolower(chunk_split($encoded, 4, ' ')) . '=='), 'Spaces, case and padding are tolerated');
    }

    public function testInvalidBase32IsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Base32::decode('MZXW1');
    }

    public function testVerificationAllowsOneStepOfDriftAndRefusesReplays(): void
    {
        $now = 1_800_000_000;
        $step = Totp::step($now);
        $code = Totp::code(self::RFC_SECRET, $step);

        self::assertSame($step, Totp::verify(self::RFC_SECRET, $code, $now, null));
        self::assertSame($step, Totp::verify(self::RFC_SECRET, substr($code, 0, 3) . ' ' . substr($code, 3), $now, null), 'Spaces are ignored');
        self::assertSame($step - 1, Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $step - 1), $now, null), 'Previous step');
        self::assertSame($step + 1, Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $step + 1), $now, null), 'Next step');
        self::assertNull(Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $step - 2), $now, null), 'Two steps old');
        self::assertNull(Totp::verify(self::RFC_SECRET, $code, $now, $step), 'Already used');
        self::assertNull(Totp::verify(self::RFC_SECRET, Totp::code(self::RFC_SECRET, $step - 1), $now, $step), 'Older than the last used step');
        self::assertNull(Totp::verify(self::RFC_SECRET, 'abcdef', $now, null));
        self::assertNull(Totp::verify(self::RFC_SECRET, '1234567', $now, null));
    }

    public function testProvisioningUriIsEncoded(): void
    {
        $uri = Totp::uri('foobar', 'بوابة & Co', 'a+b@example.com');
        self::assertStringStartsWith('otpauth://totp/', $uri);
        self::assertStringContainsString('secret=MZXW6YTBOI', $uri);
        self::assertStringNotContainsString(' ', $uri);
        self::assertStringNotContainsString('&Co', $uri);
    }

    public function testRecoveryCodesAreConsumedOnce(): void
    {
        $codes = RecoveryCodes::generate();
        self::assertCount(RecoveryCodes::COUNT, array_unique($codes));
        self::assertMatchesRegularExpression('/^[a-z2-9]{5}-[a-z2-9]{5}$/', $codes[0]);
        $hashes = array_map(RecoveryCodes::hash(...), $codes);

        $remaining = RecoveryCodes::consume($hashes, strtoupper(str_replace('-', ' ', $codes[3])));
        self::assertNotNull($remaining, 'Case, spaces and dashes do not matter');
        self::assertCount(9, $remaining);
        self::assertNull(RecoveryCodes::consume($remaining, $codes[3]));
        self::assertNull(RecoveryCodes::consume($hashes, 'aaaaa-aaaaa'));
    }
}
