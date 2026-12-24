<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension\Marketplace;

use Cms\Contracts\Auth\AuthorizationException;
use Cms\Extension\Marketplace\RegistryCatalogue;
use Cms\Extension\Marketplace\RegistryIndex;
use Cms\Extension\Marketplace\RegistryService;
use Cms\Extension\Package\TrustedKeys;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Which registry indexes a site accepts (ADR-044): only those signed by the
 * pinned key, never an older one, never a serial reused for other content.
 */
#[CoversClass(RegistryService::class)]
#[CoversClass(RegistryCatalogue::class)]
final class RegistryRefreshTest extends MarketplaceTestCase
{
    public function testASignedIndexIsAcceptedRecordedAndAudited(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust();

        $index = $this->refresh();

        self::assertSame(1, $index->serial);
        self::assertNotNull($index->package('plugin', 'sample-notes'));
        $status = $this->registries()->status()[0];
        self::assertSame([self::REGISTRY, 1, 'file', null, 1, 1], [$status['name'], $status['serial'], $status['source'], $status['error'], $status['packages'], $status['vendors']]);
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'extension.registry.accepted')->count());
        self::assertArrayHasKey('acme-1', $this->app->make(TrustedKeys::class)->all(), 'Vendor keys the registry vouches for are trusted for package signatures.');
    }

    public function testAnIndexNotSignedByThePinnedKeyIsRefusedAndTheLastOneKept(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust();
        $this->refresh();

        file_put_contents($this->registryDir . '/index.json', str_replace('"Acme"', '"Acme Evil"', (string) file_get_contents($this->registryDir . '/index.json')));
        $this->expectRefusal('marketplace.error.index_signature', fn() => $this->refresh());
        $kept = $this->catalogue()->index(self::REGISTRY);
        self::assertNotNull($kept);
        self::assertSame(1, $kept->serial, 'The accepted index stays in use.');
        self::assertSame('Acme', $kept->vendors['acme-1']->vendor);
        $status = $this->registries()->status()[0];
        self::assertSame('marketplace.error.index_signature', $status['error']['key'] ?? null);
        self::assertSame(1, $this->db->table('audit_log')->where('action', 'extension.registry.refused')->count());

        // A key other than the pinned one.
        $this->build();
        $this->trust(publicKey: base64_encode($this->vendorKey->publicKey));
        $this->expectRefusal('marketplace.error.index_signature', fn() => $this->refresh());
    }

    public function testAnOlderIndexIsRefused(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $old = [(string) file_get_contents($this->registryDir . '/index.json'), (string) file_get_contents($this->registryDir . '/index.json.sig')];
        $this->workspace->yank('plugin', 'sample-notes', '1.0.0', 'Security problem.', 'critical', 'Update now.');
        $this->build();
        $this->trust();
        self::assertSame(2, $this->refresh()->serial);

        // An attacker serves the older, validly signed index to hide the withdrawal.
        file_put_contents($this->registryDir . '/index.json', $old[0]);
        file_put_contents($this->registryDir . '/index.json.sig', $old[1]);
        $e = $this->expectRefusal('marketplace.error.index_rollback', fn() => $this->refresh());
        self::assertSame(['serial' => '1', 'accepted' => '2'], array_intersect_key($e->params, ['serial' => 1, 'accepted' => 1]));
        self::assertTrue($this->catalogue()->index(self::REGISTRY)?->package('plugin', 'sample-notes')?->versions[0]->isYanked());
    }

    public function testTheSameSerialMayNotCarryOtherContent(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust();
        $this->refresh();
        self::assertSame(1, $this->refresh()->serial, 'Refreshing the same index again is fine.');

        $this->resign(static fn(RegistryIndex $index): RegistryIndex => $index);
        $json = (string) file_get_contents($this->registryDir . '/index.json');
        $this->refresh();
        // Serial 2 signed again with other content.
        $this->resign(static fn(RegistryIndex $index): RegistryIndex => new RegistryIndex($index->registry, $index->serial, $index->builtAt->modify('+1 second'), $index->vendors, $index->packages));
        $other = str_replace('"serial": 3', '"serial": 2', (string) file_get_contents($this->registryDir . '/index.json'));
        self::assertNotSame($json, $other);
        file_put_contents($this->registryDir . '/index.json', $other);
        file_put_contents($this->registryDir . '/index.json.sig', \Cms\Extension\Marketplace\IndexSignature::create(self::REGISTRY, $other, $this->registryKey->secretKey));
        $this->expectRefusal('marketplace.error.index_serial_reused', fn() => $this->refresh());
    }

    public function testAnIndexFromTheFutureOrForAnotherRegistryIsRefused(): void
    {
        $this->publish('1.0.0');
        $this->workspace->build($this->registryKey, $this->now()->modify('+3 days'));
        $this->trust();
        $this->expectRefusal('marketplace.error.index_future', fn() => $this->refresh());

        // Signed by the right key, but for another registry name: the signature covers the name.
        $json = str_replace('"registry": "test"', '"registry": "other"', (string) file_get_contents($this->registryDir . '/index.json'));
        file_put_contents($this->registryDir . '/index.json', $json);
        file_put_contents($this->registryDir . '/index.json.sig', \Cms\Extension\Marketplace\IndexSignature::create('other', $json, $this->registryKey->secretKey));
        $this->expectRefusal('marketplace.error.index_signature', fn() => $this->refresh());

        file_put_contents($this->registryDir . '/index.json.sig', \Cms\Extension\Marketplace\IndexSignature::create(self::REGISTRY, $json, $this->registryKey->secretKey));
        $this->expectRefusal('marketplace.error.index_invalid', fn() => $this->refresh());
    }

    public function testARemoteIndexIsFetchedAndAnUnreachableRegistryIsReported(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust(remote: true);
        $this->refresh();
        self::assertSame(['https://registry.test/index.json', 'https://registry.test/index.json.sig'], $this->transport()->requested);
        self::assertSame('fetch', $this->registries()->status()[0]['source']);

        $this->transport()->offline = true;
        $this->expectRefusal('marketplace.error.fetch_failed', fn() => $this->refresh());
        self::assertSame(1, $this->catalogue()->index(self::REGISTRY)?->serial);
    }

    public function testAnIndexCanBeUploadedForASiteWithoutInternet(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust(remote: true);
        $this->transport()->offline = true;

        $index = $this->registries()->import(self::REGISTRY, (string) file_get_contents($this->registryDir . '/index.json'), (string) file_get_contents($this->registryDir . '/index.json.sig'));

        self::assertSame(1, $index->serial);
        self::assertSame('upload', $this->registries()->status()[0]['source']);
        $this->expectRefusal('marketplace.error.index_signature', fn() => $this->registries()->import(self::REGISTRY, (string) file_get_contents($this->registryDir . '/index.json') . ' ', (string) file_get_contents($this->registryDir . '/index.json.sig')));
        $this->expectRefusal('marketplace.error.unknown_registry', fn() => $this->registries()->import('nope', '{}', '{}'));
    }

    public function testARegistryIsUsedOnlyWhenConfiguredCorrectly(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust(publicKey: 'not-a-key');

        self::assertSame([], $this->registries()->refresh());
        self::assertSame([], $this->registries()->status());
        self::assertSame([], $this->catalogue()->indexes());
    }

    public function testARevokedVendorKeyIsNoLongerTrustedForSignatures(): void
    {
        $this->publish('1.0.0');
        $this->build();
        $this->trust(extra: ['trusted_keys' => ['acme-1' => base64_encode($this->vendorKey->publicKey)]]);
        $this->refresh();
        self::assertArrayHasKey('acme-1', $this->app->make(TrustedKeys::class)->all());

        $this->workspace->revokeVendor('acme-1', 'Leaked.');
        $this->build();
        $this->refresh();
        $this->app->make(RegistryCatalogue::class)->forget();

        self::assertArrayNotHasKey('acme-1', $this->app->make(TrustedKeys::class)->all(), 'A registry revocation wins over the site\'s own list.');
        self::assertSame(['acme-1' => 'Leaked.'], $this->app->make(TrustedKeys::class)->revoked());

        // A key of the site's own that only shares the id is not affected.
        $own = sodium_crypto_sign_publickey(sodium_crypto_sign_keypair());
        $this->trust(extra: ['trusted_keys' => ['acme-1' => base64_encode($own)]]);
        self::assertSame($own, $this->app->make(TrustedKeys::class)->all()['acme-1'] ?? null);
        self::assertSame([], $this->app->make(TrustedKeys::class)->revoked());
    }

    public function testOnlySuperAdministratorsMayRefresh(): void
    {
        $this->trust();
        $this->actAs($this->createUser('editor@example.com', ['editor']));

        $this->expectException(AuthorizationException::class);
        $this->registries()->refresh();
    }

    private function catalogue(): RegistryCatalogue
    {
        $catalogue = $this->app->make(RegistryCatalogue::class);
        $catalogue->forget();

        return $catalogue;
    }
}
