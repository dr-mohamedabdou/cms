<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Platform;

use Cms\Contracts\Platform\LicenseState;
use Cms\Database\Connection;
use Cms\Database\DatabaseConfig;
use Cms\Foundation\Clock\FrozenClock;
use Cms\Foundation\Config\Config;
use Cms\Foundation\Paths;
use Cms\Platform\Identity\IdentityRepository;
use Cms\Platform\License\LocalLicenseProvider;
use Cms\Testing\Support\TestApplication;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LocalLicenseProvider::class)]
final class LicenseTest extends TestCase
{
    private string $siteRoot;
    /** @var non-empty-string */
    private string $vendorSecret;
    private string $vendorPublic;

    protected function setUp(): void
    {
        $this->siteRoot = TestApplication::temporarySiteRoot();
        $pair = sodium_crypto_sign_keypair();
        $this->vendorSecret = sodium_crypto_sign_secretkey($pair);
        $this->vendorPublic = sodium_crypto_sign_publickey($pair);
    }

    public function testNoLicenseFileMeansCommunityEdition(): void
    {
        self::assertSame(LicenseState::Community, $this->provider()->status()->state);
    }

    public function testValidSignedLicense(): void
    {
        $this->writeLicense(['license_id' => 'L-1', 'edition' => 'enterprise', 'licensee' => 'Ministry', 'features' => ['sso'], 'valid_until' => '2027-12-31T00:00:00Z', 'domains' => ['example.gov']]);
        $status = $this->provider()->status();

        self::assertSame(LicenseState::Valid, $status->state, (string) $status->reason);
        self::assertSame('enterprise', $status->edition);
        self::assertTrue($status->hasFeature('sso'));
        self::assertFalse($status->hasFeature('other'));
    }

    public function testExpiredLicenseKeepsTheSiteRunning(): void
    {
        $this->writeLicense(['license_id' => 'L-1', 'edition' => 'enterprise', 'features' => ['sso'], 'valid_until' => '2026-01-01T00:00:00Z']);
        $status = $this->provider()->status();

        self::assertSame(LicenseState::Expired, $status->state);
        self::assertFalse($status->hasFeature('sso'));
    }

    public function testTamperedForeignOrMisboundLicensesAreInvalid(): void
    {
        $payload = json_encode(['license_id' => 'L-1', 'edition' => 'enterprise'], JSON_THROW_ON_ERROR);
        $signature = sodium_crypto_sign_detached($payload, $this->vendorSecret);
        $this->writeRaw(str_replace('enterprise', 'ultimate', $payload), $signature);
        self::assertSame(LicenseState::Invalid, $this->provider()->status()->state, 'Tampered payload');

        $this->writeRaw($payload, sodium_crypto_sign_detached($payload, $this->otherSecret()));
        self::assertSame(LicenseState::Invalid, $this->provider()->status()->state, 'Signed by an untrusted key');

        $this->writeLicense(['license_id' => 'L-1', 'edition' => 'enterprise', 'domains' => ['other.gov']]);
        self::assertSame(LicenseState::Invalid, $this->provider()->status()->state, 'Different domain');

        file_put_contents($this->siteRoot . '/config/license.json', 'not json');
        self::assertSame(LicenseState::Invalid, $this->provider()->status()->state, 'Malformed file');
    }

    /**
     * @return non-empty-string
     */
    private function otherSecret(): string
    {
        return sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function writeLicense(array $payload): void
    {
        $json = json_encode($payload, JSON_THROW_ON_ERROR);
        $this->writeRaw($json, sodium_crypto_sign_detached($json, $this->vendorSecret));
    }

    private function writeRaw(string $payload, string $signature): void
    {
        file_put_contents($this->siteRoot . '/config/license.json', json_encode(['payload' => base64_encode($payload), 'signature' => base64_encode($signature)], JSON_THROW_ON_ERROR));
    }

    private function provider(): LocalLicenseProvider
    {
        $paths = Paths::detect(dirname(__DIR__, 3), $this->siteRoot . '/public', $this->siteRoot);
        $config = new Config(['app' => ['url' => 'https://example.gov'], 'license' => ['vendor_public_keys' => [base64_encode($this->vendorPublic)]]]);
        // The repository is only queried for installation-bound licenses.
        $identities = new IdentityRepository(new Connection(new DatabaseConfig('127.0.0.1', 3306, '', '', '')));

        return new LocalLicenseProvider($paths, $config, $identities, new FrozenClock(new \DateTimeImmutable('2026-12-06T00:00:00Z')));
    }
}
