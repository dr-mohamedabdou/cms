<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Frontend;

use Cms\Contracts\Site\SiteContext;
use Cms\Foundation\Clock\FrozenClock;
use Cms\Foundation\Config\Config;
use Cms\Foundation\Config\ConfigException;
use Cms\Frontend\SecurityTxt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SecurityTxt::class)]
final class SecurityTxtTest extends TestCase
{
    public function testNoContactMeansNoFile(): void
    {
        self::assertNull($this->build([])->text());
        self::assertNull($this->build(['contact' => [], 'expires' => '2027-06-30'])->text());
    }

    public function testAFullFileFollowsRfc9116(): void
    {
        $text = $this->build([
            'contact' => ['mailto:security@example.org', 'https://example.org/report'],
            'expires' => '2027-06-30',
            'encryption' => 'https://example.org/pgp.asc',
            'policy' => 'https://example.org/disclosure',
            'preferred_languages' => 'en, ar',
        ])->text();

        self::assertSame(
            "Contact: mailto:security@example.org\n"
            . "Contact: https://example.org/report\n"
            . "Expires: 2027-07-01T00:00:00Z\n"
            . "Encryption: https://example.org/pgp.asc\n"
            . "Policy: https://example.org/disclosure\n"
            . "Preferred-Languages: en, ar\n"
            . "Canonical: https://www.example.org/.well-known/security.txt\n",
            $text,
        );
    }

    public function testTheFileDisappearsAfterItsExpiryDay(): void
    {
        $config = ['contact' => ['tel:+20 2 1234 5678'], 'expires' => '2026-12-24'];

        self::assertNotNull($this->build($config, '2026-12-24 23:59:59')->text());
        self::assertNull($this->build($config, '2026-12-25 00:00:00')->text());
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function malformed(): iterable
    {
        $ok = ['contact' => ['mailto:security@example.org'], 'expires' => '2027-06-30'];

        yield 'no expiry' => [['contact' => ['mailto:security@example.org']]];
        yield 'expiry not a date' => [['expires' => 'next year'] + $ok];
        yield 'expiry not a real day' => [['expires' => '2027-02-30'] + $ok];
        yield 'contact without a scheme' => [['contact' => ['security@example.org']] + $ok];
        yield 'contact over http' => [['contact' => ['http://example.org/report']] + $ok];
        yield 'contact with a line break' => [['contact' => ["mailto:a@example.org\nPolicy: x"]] + $ok];
        yield 'contacts not a list of strings' => [['contact' => [42]] + $ok];
        yield 'policy over http' => [['policy' => 'http://example.org/p'] + $ok];
        yield 'languages malformed' => [['preferred_languages' => 'English; Arabic'] + $ok];
    }

    /**
     * @param array<string, mixed> $disclosure
     */
    #[DataProvider('malformed')]
    public function testAMalformedEntryIsAConfigurationError(array $disclosure): void
    {
        $this->expectException(ConfigException::class);
        $this->build($disclosure)->text();
    }

    /**
     * @param array<string, mixed> $disclosure
     */
    private function build(array $disclosure, string $now = '2026-12-24 12:00:00'): SecurityTxt
    {
        return new SecurityTxt(
            new Config(['security' => ['disclosure' => $disclosure]]),
            new FrozenClock(new \DateTimeImmutable($now, new \DateTimeZone('UTC'))),
            new SiteContext('Example', 'https://www.example.org', 'en', ['en', 'ar'], 'UTC', 'default', null, 'production'),
        );
    }
}
