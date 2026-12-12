<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\StarterPack;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Extension\ExtensionRepository;
use Cms\Settings\SettingsService;
use Cms\StarterPack\StarterPackService;

/**
 * System → Starter packs, and the site a pack builds (ADR-029).
 */
final class StarterPackAdminTest extends StarterPackTestCase
{
    public function testASuperAdministratorAppliesAPackAndRemovesItsSamples(): void
    {
        $this->shipped('business');
        $this->shipped('blog');
        $client = $this->client();
        $this->signIn($client, $this->createUser('owner@example.com', [SystemRoles::SUPER_ADMIN], twoFactor: true));

        $page = (string) $client->get('/admin/starter-packs')->getBody();
        self::assertStringContainsString('General Business', $page);
        self::assertStringContainsString('Blog &amp; Publishing', $page);
        self::assertStringNotContainsString('This site already has content.', $page);

        $response = $client->post('/admin/starter-packs/business/apply', ['sample' => '1']);
        self::assertSame(303, $response->getStatusCode());
        self::assertNotNull($this->service(ExtensionRepository::class)->find('starter_pack', 'business'));
        $page = (string) $client->get('/admin/starter-packs')->getBody();
        self::assertStringContainsString('The starter pack business was applied.', $page);
        self::assertStringContainsString('This site already has content.', $page);
        self::assertStringContainsString('/admin/starter-packs/business/remove-samples', $page);

        $home = $client->get('/');
        self::assertSame(200, $home->getStatusCode());
        $body = (string) $home->getBody();
        self::assertStringContainsString('We help customers with dependable services and clear prices.', $body);
        self::assertStringContainsString('Consulting', $body, 'The primary menu');
        self::assertStringContainsString('Opening hours', $body, 'The sidebar region');
        self::assertStringContainsString('نساعد عملاءنا بخدمات موثوقة وأسعار واضحة.', (string) $client->get('/ar')->getBody());

        $client->post('/admin/starter-packs/business/remove-samples');
        self::assertStringContainsString('4 sample items were moved to the trash.', (string) $client->get('/admin/starter-packs')->getBody());

        $client->post('/admin/starter-packs/business/apply');
        self::assertStringContainsString('The starter pack business has already been applied.', (string) $client->get('/admin/starter-packs')->getBody());
    }

    public function testThePackChosenAtInstallationIsOfferedUntilAppliedOrDismissed(): void
    {
        $this->shipped('blog');
        $this->service(SettingsService::class)->set(StarterPackService::NAMESPACE, 'pending', ['slug' => 'blog', 'sample' => false]);
        $client = $this->client();
        $this->signIn($client, $this->createUser('owner@example.com', [SystemRoles::SUPER_ADMIN], twoFactor: true));

        self::assertStringContainsString('The starter pack blog was chosen during installation', (string) $client->get('/admin/starter-packs')->getBody());
        $client->post('/admin/starter-packs/pending/dismiss');
        $page = (string) $client->get('/admin/starter-packs')->getBody();
        self::assertStringContainsString('will not be offered again', $page);
        self::assertStringNotContainsString('was chosen during installation', $page);
    }

    public function testAdministratorsCannotApplyPacks(): void
    {
        $this->shipped('blog');
        $client = $this->client();
        $this->signIn($client, $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));

        self::assertSame(403, $client->get('/admin/starter-packs')->getStatusCode());
        self::assertSame(403, $client->post('/admin/starter-packs/blog/apply')->getStatusCode());
        self::assertNull($this->service(ExtensionRepository::class)->find('starter_pack', 'blog'));
    }
}
