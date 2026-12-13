<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Management;

use Cms\Management\Signature\SignatureParser;
use Cms\Management\Signature\SignatureProfile;
use Cms\Management\Signature\VerificationFailure;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SignatureParser::class)]
#[CoversClass(SignatureProfile::class)]
final class SignatureParserTest extends TestCase
{
    private const string INPUT = 'sig1=("@method" "@target-uri" "content-digest" "x-cms-installation" "x-cms-nonce");created=1733479200;keyid="platform:acme";alg="ed25519"';

    public function testAWellFormedSignatureIsRead(): void
    {
        $bytes = random_bytes(64);
        $parsed = SignatureParser::parse(self::INPUT, 'sig1=:' . base64_encode($bytes) . ':');

        self::assertSame('sig1', $parsed->label);
        self::assertSame(SignatureProfile::REQUEST_COMPONENTS, $parsed->components);
        self::assertSame(substr(self::INPUT, 5), $parsed->params);
        self::assertSame(1733479200, $parsed->created);
        self::assertSame('platform:acme', $parsed->keyId);
        self::assertSame('ed25519', $parsed->algorithm);
        self::assertSame($bytes, $parsed->signature);
    }

    public function testParametersMayComeInAnyOrder(): void
    {
        $input = 'sig1=("@method");alg="ed25519";keyid="platform:acme";created=5';
        self::assertSame(5, SignatureParser::parse($input, 'sig1=:' . base64_encode(random_bytes(64)) . ':')->created);
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function malformed(): iterable
    {
        $signature = 'sig1=:' . base64_encode(str_repeat('a', 64)) . ':';

        yield 'empty' => ['', $signature];
        yield 'two signatures' => [self::INPUT . ', ' . self::INPUT, $signature];
        yield 'token component' => ['sig1=(@method);created=1;keyid="k";alg="ed25519"', $signature];
        yield 'no created' => ['sig1=("@method");keyid="k";alg="ed25519"', $signature];
        yield 'created as string' => ['sig1=("@method");created="1";keyid="k";alg="ed25519"', $signature];
        yield 'key id as token' => ['sig1=("@method");created=1;keyid=k;alg="ed25519"', $signature];
        yield 'repeated parameter' => ['sig1=("@method");created=1;created=2;keyid="k";alg="ed25519"', $signature];
        yield 'unknown parameter' => ['sig1=("@method");created=1;keyid="k";alg="ed25519";tag="x"', $signature];
        yield 'escaped quote' => ['sig1=("@method");created=1;keyid="k\\"";alg="ed25519"', $signature];
        yield 'trailing newline' => [self::INPUT . "\n", $signature];
        yield 'label mismatch' => [self::INPUT, 'sig2=:' . base64_encode(str_repeat('a', 64)) . ':'];
        yield 'short signature' => [self::INPUT, 'sig1=:' . base64_encode(str_repeat('a', 63)) . ':'];
        yield 'long signature' => [self::INPUT, 'sig1=:' . base64_encode(str_repeat('a', 65)) . ':'];
        yield 'not base64' => [self::INPUT, 'sig1=:' . str_repeat('*', 86) . '==:'];
    }

    #[DataProvider('malformed')]
    public function testMalformedHeadersAreRefused(string $input, string $signature): void
    {
        $this->expectException(VerificationFailure::class);
        SignatureParser::parse($input, $signature);
    }

    public function testTheSignatureBaseFollowsRfc9421(): void
    {
        $params = SignatureProfile::params(['"@method"', '"@target-uri"'], 7, 'platform:acme');
        self::assertSame('("@method" "@target-uri");created=7;keyid="platform:acme";alg="ed25519"', $params);
        self::assertSame(
            "\"@method\": GET\n\"@target-uri\": https://example.com/x\n\"@signature-params\": " . $params,
            SignatureProfile::base([['"@method"', 'GET'], ['"@target-uri"', 'https://example.com/x']], $params),
        );

        $this->expectException(\InvalidArgumentException::class);
        SignatureProfile::base([['"x-cms-nonce"', "a\nb"]], $params);
    }

    public function testNonces(): void
    {
        $nonce = SignatureProfile::nonce();
        self::assertMatchesRegularExpression('/^[A-Za-z0-9_-]{22}$/D', $nonce);
        self::assertSame(16, strlen((string) SignatureProfile::nonceBytes($nonce)));
        self::assertNull(SignatureProfile::nonceBytes($nonce . "\n"));
        self::assertNull(SignatureProfile::nonceBytes('AAAAAAAAAAAAAAAAAAAAAB'));
        self::assertNull(SignatureProfile::nonceBytes('AAAAAAAAAAAAAAAAAAAAA+'));
        self::assertSame('sha-256=:47DEQpj8HBSa+/TImW+5JCeuQeRkm5NMpJWZG3hSuFU=:', SignatureProfile::digest(''));
    }
}
