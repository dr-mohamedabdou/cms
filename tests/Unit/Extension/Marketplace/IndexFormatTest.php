<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Extension\Marketplace;

use Cms\Extension\ExtensionException;
use Cms\Extension\Marketplace\IndexParser;
use Cms\Extension\Marketplace\IndexSignature;
use Cms\Extension\Marketplace\IndexWriter;
use Cms\Extension\Marketplace\RegistryIndex;
use Cms\Extension\Marketplace\RegistryPackage;
use Cms\Extension\Marketplace\RegistryVersion;
use Cms\Extension\Marketplace\VendorKey;
use Cms\Extension\Marketplace\Yank;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The registry index format and its signature (ADR-044, docs/MARKETPLACE.md):
 * strict about every field, and bound to the registry's name.
 */
#[CoversClass(IndexParser::class)]
#[CoversClass(IndexWriter::class)]
#[CoversClass(IndexSignature::class)]
final class IndexFormatTest extends TestCase
{
    public function testWhatTheWriterWritesParsesBackEqual(): void
    {
        $index = self::index();
        $json = IndexWriter::json($index);

        self::assertEquals($index, IndexParser::parse($json, 'test'));
        self::assertSame($json, IndexWriter::json(IndexParser::parse($json, 'test')));
        $yank = IndexParser::parse($json, 'test')->package('plugin', 'notes')?->versions[1]->yank;
        self::assertNotNull($yank);
        self::assertTrue($yank->isSecurity());
        self::assertSame('حدّث.', $yank->text('ar'));
    }

    /**
     * @return iterable<string, array{callable(array<mixed>): array<mixed>}>
     */
    public static function malformed(): iterable
    {
        yield 'another registry' => [static fn(array $d): array => ['registry' => 'other'] + $d];
        yield 'serial zero' => [static fn(array $d): array => ['serial' => 0] + $d];
        yield 'serial as text' => [static fn(array $d): array => ['serial' => '5'] + $d];
        yield 'unknown top-level key' => [static fn(array $d): array => $d + ['extra' => 1]];
        yield 'missing key' => [static function (array $d): array {
            unset($d['vendors']);

            return $d;
        }];
        yield 'other format' => [static fn(array $d): array => ['format' => 2] + $d];
        yield 'time without zone' => [static fn(array $d): array => ['built_at' => '2026-12-24 10:00:00'] + $d];
        yield 'download outside the registry' => [static fn(array $d): array => self::version($d, ['download' => '../secret.zip'])];
        yield 'absolute download' => [static fn(array $d): array => self::version($d, ['download' => '/etc/x.zip'])];
        yield 'download URL' => [static fn(array $d): array => self::version($d, ['download' => 'https://elsewhere.example/x.zip'])];
        yield 'not a zip' => [static fn(array $d): array => self::version($d, ['download' => 'packages/x.php'])];
        yield 'unknown key id' => [static fn(array $d): array => self::version($d, ['key_id' => 'nobody'])];
        yield 'too large' => [static fn(array $d): array => self::version($d, ['size' => 30 * 1024 * 1024])];
        yield 'bad checksum' => [static fn(array $d): array => self::version($d, ['checksum' => 'abc'])];
        yield 'bad version' => [static fn(array $d): array => self::version($d, ['version' => '1.0'])];
        yield 'bad capability' => [static fn(array $d): array => self::version($d, ['capabilities' => ['Bad Cap']])];
        yield 'bad severity' => [static fn(array $d): array => self::version($d, ['yanked' => ['reason' => 'x', 'severity' => 'urgent']])];
        yield 'unknown version key' => [static fn(array $d): array => self::version($d, ['signature' => 'x'])];
        yield 'package listed twice' => [static function (array $d): array {
            self::assertIsArray($d['packages']);
            $d['packages'][] = $d['packages'][0];

            return $d;
        }];
        yield 'bad public key' => [static function (array $d): array {
            self::assertIsArray($d['vendors']);
            self::assertIsArray($d['vendors']['acme-1']);
            $d['vendors']['acme-1']['public_key'] = base64_encode('short');

            return $d;
        }];
        yield 'http homepage' => [static function (array $d): array {
            self::assertIsArray($d['packages']);
            self::assertIsArray($d['packages'][0]);
            $d['packages'][0]['homepage'] = 'http://example.com';

            return $d;
        }];
        yield 'name without English' => [static function (array $d): array {
            self::assertIsArray($d['packages']);
            self::assertIsArray($d['packages'][0]);
            $d['packages'][0]['name'] = ['ar' => 'ملاحظات'];

            return $d;
        }];
    }

    /**
     * @param callable(array<mixed>): array<mixed> $change
     */
    #[DataProvider('malformed')]
    public function testAMalformedIndexIsRefused(callable $change): void
    {
        $data = json_decode(IndexWriter::json(self::index()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $json = json_encode($change($data), JSON_THROW_ON_ERROR);

        try {
            IndexParser::parse($json, 'test');
            self::fail('Accepted: ' . $json);
        } catch (ExtensionException $e) {
            self::assertSame('marketplace.error.index_invalid', $e->key);
        }
    }

    public function testADraftMayHaveSerialZero(): void
    {
        $json = IndexWriter::json(new RegistryIndex('test', 0, new \DateTimeImmutable('2026-12-24T10:00:00Z'), [], []));
        self::assertSame(0, IndexParser::parse($json, 'test', true)->serial);
        $this->expectException(ExtensionException::class);
        IndexParser::parse($json, 'test');
    }

    public function testNotJsonAndTooLarge(): void
    {
        foreach (['{', '[]', str_repeat(' ', IndexParser::MAX_BYTES + 1)] as $json) {
            try {
                IndexParser::parse($json, 'test');
                self::fail('Accepted');
            } catch (ExtensionException $e) {
                self::assertSame('marketplace.error.index_invalid', $e->key);
            }
        }
    }

    public function testTheSignatureCoversTheIndexAndTheRegistryName(): void
    {
        $pair = sodium_crypto_sign_keypair();
        $secret = sodium_crypto_sign_secretkey($pair);
        $public = sodium_crypto_sign_publickey($pair);
        $json = IndexWriter::json(self::index());
        $signature = IndexSignature::create('test', $json, $secret);

        self::assertTrue(IndexSignature::verify('test', $json, $signature, $public));
        self::assertFalse(IndexSignature::verify('test', $json . ' ', $signature, $public), 'Any change to the bytes.');
        self::assertFalse(IndexSignature::verify('other', $json, $signature, $public), 'Another registry name.');
        self::assertFalse(IndexSignature::verify('test', $json, $signature, sodium_crypto_sign_publickey(sodium_crypto_sign_keypair())), 'Another key.');
        self::assertFalse(IndexSignature::verify('test', $json, 'not json', $public));
        self::assertFalse(IndexSignature::verify('test', $json, '{"format":1,"algorithm":"rsa","signature":"eA=="}', $public));
        self::assertFalse(IndexSignature::verify('test', $json, str_repeat(' ', 5000) . $signature, $public), 'Oversized signature files are not read.');
    }

    private static function index(): RegistryIndex
    {
        $key = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
        $time = new \DateTimeImmutable('2026-12-24T10:00:00Z');
        $version = static fn(string $v, ?Yank $yank): RegistryVersion => new RegistryVersion(
            $v,
            $time,
            'packages/plugin/notes/notes-' . $v . '.zip',
            1234,
            str_repeat('a', 64),
            str_repeat('b', 64),
            'acme-1',
            '>=1.0',
            '>=8.3',
            ['database', 'mail.send'],
            $time,
            str_repeat('c', 64),
            1,
            $yank,
        );

        return new RegistryIndex('test', 7, $time, [
            'acme-1' => new VendorKey('acme-1', 'Acme', $key, false, null),
            'old-1' => new VendorKey('old-1', 'Acme', $key, true, 'Rotated.'),
        ], [
            'plugin:notes' => new RegistryPackage('plugin', 'notes', ['en' => 'Notes', 'ar' => 'ملاحظات'], ['en' => 'Keeps notes.'], 'Acme', 'https://acme.example/notes', [
                $version('1.1.0', null),
                $version('1.0.0', new Yank('Stored XSS.', 'high', ['en' => 'Update.', 'ar' => 'حدّث.'], '1.1.0')),
            ]),
        ]);
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $change
     *
     * @return array<mixed>
     */
    private static function version(array $data, array $change): array
    {
        self::assertIsArray($data['packages']);
        self::assertIsArray($data['packages'][0]);
        self::assertIsArray($data['packages'][0]['versions']);
        self::assertIsArray($data['packages'][0]['versions'][0]);
        $data['packages'][0]['versions'][0] = array_replace($data['packages'][0]['versions'][0], $change);

        return $data;
    }
}
