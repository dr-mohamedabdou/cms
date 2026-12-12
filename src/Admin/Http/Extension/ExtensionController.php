<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Extension;

use Cms\Admin\Http\AdminPage;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Extension\ExtensionException;
use Cms\Extension\ExtensionRepository;
use Cms\Extension\Lifecycle\PluginManager;
use Cms\Extension\Package\InstallPolicy;
use Cms\Extension\Plugin\PluginDiscovery;
use Cms\Extension\Runtime\SafeMode;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * System → Extensions (`extensions.manage`, Super Administrators, ADR-029):
 * the plugins on disk, their state, signature and integrity, and the
 * lifecycle actions. Every action asks for the password again.
 */
final readonly class ExtensionController
{
    private const string PATH = '/admin/extensions';

    public function __construct(
        private AdminPage $page,
        private PluginDiscovery $discovery,
        private ExtensionRepository $records,
        private PluginManager $plugins,
        private InstallPolicy $policy,
        private SafeMode $safeMode,
        private TranslatorInterface $translator,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $records = $this->records->all('plugin');
        $list = [];
        foreach ($this->discovery->all() as $slug => $found) {
            $manifest = $found['manifest'];
            $record = $records[$slug] ?? null;
            unset($records[$slug]);
            $list[] = [
                'slug' => $slug,
                'valid' => $manifest !== null,
                'name' => $manifest === null ? $slug : $manifest->label($locale),
                'description' => $manifest === null ? '' : $manifest->summary($locale),
                'author' => $manifest === null ? '' : $manifest->author,
                'version' => $manifest === null ? '' : $manifest->version,
                'installed_version' => $record === null ? null : $record->version,
                'status' => $record === null ? 'available' : $record->status,
                'signature' => $record === null ? null : $record->signatureStatus,
                'capabilities' => $manifest === null ? [] : $manifest->capabilities,
                'upgradable' => $record !== null && $manifest !== null && version_compare($manifest->version, $record->version, '>'),
                'modified' => $record === null ? false : ($this->plugins->isModified($record) ?? false),
                'last_error' => $record === null ? null : $record->lastError,
                'files_missing' => false,
                'errors' => array_map(fn(array $error): string => $this->translator->translate($error[0], $error[1], $locale), $found['errors']),
            ];
        }
        foreach ($records as $slug => $record) {
            $list[] = [
                'slug' => $slug, 'valid' => false, 'name' => $slug, 'description' => '', 'author' => '', 'version' => '',
                'installed_version' => $record->version, 'status' => $record->status, 'signature' => $record->signatureStatus,
                'capabilities' => [], 'upgradable' => false, 'modified' => false, 'last_error' => $record->lastError,
                'files_missing' => true, 'errors' => [],
            ];
        }

        return $this->page->render($request, 'admin/extensions/index.html.twig', [
            'page_title' => 'extensions.title',
            'plugins' => $list,
            'policy' => $this->policy->mode(),
            'install_allowed' => $this->policy->allowsInstall(),
            'safe_mode' => $this->safeMode->enabled(),
        ]);
    }

    public function install(ServerRequestInterface $request): ResponseInterface
    {
        return $this->step($request, 'installed', fn(string $slug): mixed => $this->plugins->install($slug));
    }

    public function activate(ServerRequestInterface $request): ResponseInterface
    {
        return $this->step($request, 'activated', fn(string $slug): mixed => $this->plugins->activate($slug));
    }

    public function deactivate(ServerRequestInterface $request): ResponseInterface
    {
        return $this->step($request, 'deactivated', fn(string $slug): mixed => $this->plugins->deactivate($slug));
    }

    public function upgrade(ServerRequestInterface $request): ResponseInterface
    {
        return $this->step($request, 'upgraded', fn(string $slug): mixed => $this->plugins->upgrade($slug));
    }

    public function uninstall(ServerRequestInterface $request): ResponseInterface
    {
        $keep = $this->page->input($request, 'keep_data') === '1';

        return $this->step($request, $keep ? 'uninstalled_kept' : 'uninstalled', function (string $slug) use ($keep): mixed {
            $this->plugins->uninstall($slug, $keep);

            return null;
        });
    }

    /**
     * @param callable(string): mixed $action
     */
    private function step(ServerRequestInterface $request, string $done, callable $action): ResponseInterface
    {
        if (($redirect = $this->page->requireSudo($request, self::PATH)) !== null) {
            return $redirect;
        }
        $slug = $this->page->parameter($request, 'plugin');
        try {
            $action($slug);
            $this->page->flash($request, 'success', 'extensions.' . $done, ['plugin' => $slug]);
        } catch (ExtensionException $e) {
            $this->page->flash($request, 'danger', $e->key, $e->params + ['plugin' => $slug]);
        }

        return $this->page->redirect($request, self::PATH);
    }
}
