<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Extension;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Extension\Api\CapabilityNotGrantedException;
use Cms\Extension\Runtime\PluginRuntime;

/**
 * The visitor and download APIs for plugins (ADR-033): the session's CSRF
 * token, values kept for one visitor, the page path, the rate limit, list
 * inputs and file downloads.
 */
final class PluginVisitorTest extends ExtensionTestCase
{
    public function testAVisitorKeepsValuesAcrossARedirectAndIsRateLimited(): void
    {
        $this->activate();
        $client = $this->client();

        $first = $this->json($client->get('/visiting'));
        self::assertTrue($first['active']);
        self::assertSame('/visiting', $first['path']);
        self::assertSame('/visiting/keep', $first['url'], 'At the domain root the base path is empty');
        self::assertIsString($first['token']);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/D', $first['token']);
        self::assertNull($first['kept']);

        // The session's token is the one the core CSRF check accepts.
        $csrf = ['_csrf' => $first['token']];
        $response = $client->post('/visiting/keep', $csrf + ['text' => 'مرحبًا', 'tags' => ['a', 'b', ['nested']]], false);
        self::assertSame(303, $response->getStatusCode());
        $shown = $this->json($client->get('/visiting'));
        self::assertSame(['text' => 'مرحبًا', 'tags' => ['a', 'b']], $shown['kept']);
        self::assertNull($shown['again'], 'Pulled values are shown once');

        self::assertSame(303, $client->post('/visiting/keep', $csrf + ['text' => 'two'], false)->getStatusCode());
        self::assertSame(429, $client->post('/visiting/keep', $csrf + ['text' => 'three'], false)->getStatusCode(), 'The third attempt in the window is refused');

        $client->forgetCookies();
        self::assertSame(419, $client->post('/visiting/keep', ['text' => 'x'], false)->getStatusCode(), 'The core CSRF check applies');
    }

    public function testAVisitorReadsTheQueryString(): void
    {
        $this->activate();
        $client = $this->client();

        $shown = $this->json($client->get('/visiting?q=' . rawurlencode("نادية\t<b>") . '&letter[]=a'));
        self::assertSame('نادية<b>', $shown['q'], 'Control characters are dropped; escaping is left to the template.');
        self::assertSame('', $shown['letter'], 'A list is not a single value.');
        $shown = $this->json($client->get('/visiting?q=' . str_repeat('ب', 300)));
        self::assertIsString($shown['q']);
        self::assertSame(200, mb_strlen($shown['q']));
        self::assertSame('', $this->json($client->get('/visiting?q=%FF'))['q'], 'Not UTF-8.');
        self::assertSame('', $this->json($client->get('/visiting'))['q']);

        $this->expectException(\InvalidArgumentException::class);
        (new \Cms\Extension\Runtime\Services\VisitorService('visiting', $this->app))->query('Bad Name');
    }

    public function testTheVisitorNeedsThePublicRoutesCapability(): void
    {
        $this->placePlugin(self::FIXTURES . '/patterned');
        $this->plugins()->install('patterned');
        $this->plugins()->activate('patterned');
        $this->next();
        $this->app->boot();
        $context = $this->service(PluginRuntime::class)->context('patterned');

        $this->expectException(CapabilityNotGrantedException::class);
        $context->visitor();
    }

    public function testOutsideARequestTheVisitorHasNoSession(): void
    {
        $this->activate();
        $visitor = $this->service(PluginRuntime::class)->context('visiting')->visitor();

        self::assertFalse($visitor->active());
        self::assertSame('', $visitor->csrfToken());
        self::assertSame('', $visitor->path());
        $visitor->put('message', 'lost');
        self::assertNull($visitor->get('message'));
        self::assertTrue($visitor->attempt('cli', 1, 60));
        self::assertFalse($visitor->attempt('cli', 1, 60));
    }

    public function testInvalidKeysAndValuesAreRefused(): void
    {
        $this->activate();
        $visitor = $this->service(PluginRuntime::class)->context('visiting')->visitor();

        foreach (['get' => static fn() => $visitor->get('../other'), 'object' => static fn() => $visitor->put('x', new \stdClass()), 'size' => static fn() => $visitor->put('x', str_repeat('a', 70_000)), 'max' => static fn() => $visitor->attempt('ok', 0, 60), 'name' => static fn() => $visitor->attempt('Bad Name', 1, 60), 'url' => static fn() => $visitor->url('//evil.example/')] as $case => $call) {
            try {
                $call();
                self::fail('Refused: ' . $case);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testADownloadIsAnAttachmentWithASafeName(): void
    {
        $this->activate();
        $client = $this->client();
        $this->signIn($client, $this->createUser('admin@example.com', [SystemRoles::ADMINISTRATOR]));

        $response = $client->get('/admin/ext/visiting/export');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('attachment; filename="report-2026-.csv"', $response->getHeaderLine('Content-Disposition'));
        self::assertSame('text/csv; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('nosniff', $response->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('no-store', $response->getHeaderLine('Cache-Control'));
        self::assertSame("a,b\n1,2\n", (string) $response->getBody());
    }

    private function activate(): void
    {
        $this->placePlugin(self::FIXTURES . '/visiting');
        $this->plugins()->install('visiting');
        $this->plugins()->activate('visiting');
        $this->next();
        $this->app->boot();
    }

    /**
     * @return array<string, mixed>
     */
    private function json(\Psr\Http\Message\ResponseInterface $response): array
    {
        self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $data = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        /** @var array<string, mixed> $data */
        return $data;
    }
}
