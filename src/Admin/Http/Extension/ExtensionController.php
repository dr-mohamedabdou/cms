<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Extension;

use Cms\Admin\Http\AdminPage;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Extension\ExtensionException;
use Cms\Extension\ExtensionRepository;
use Cms\Extension\Lifecycle\PluginManager;
use Cms\Extension\Marketplace\ExtensionUpdates;
use Cms\Extension\Package\InstallPolicy;
use Cms\Extension\Package\PackageArchive;
use Cms\Extension\Package\PackageUploader;
use Cms\Extension\Plugin\PluginDiscovery;
use Cms\Extension\Runtime\SafeMode;
use Cms\Foundation\Paths;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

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
        private PackageUploader $uploader,
        private Paths $paths,
        private ExtensionUpdates $updates,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $records = $this->records->all('plugin');
        $listed = [];
        foreach ($this->updates->all() as $status) {
            if ($status->type !== 'plugin') {
                continue;
            }
            $yank = $status->yank();
            $listed[$status->slug] = [
                'type' => 'plugin',
                'slug' => $status->slug,
                'name' => $status->package?->label($locale) ?? $status->slug,
                'version' => $status->version,
                'registry' => $status->registry,
                'update' => $status->update?->version,
                'differs' => $status->differs,
                'revoked_key' => $status->revokedKey,
                'level' => $status->level(),
                'yank' => $yank === null ? null : ['reason' => $yank->reason, 'severity' => $yank->severity, 'text' => $yank->text($locale), 'fixed_in' => $yank->fixedIn],
            ];
        }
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
                'registry' => $listed[$slug] ?? null,
                'errors' => array_map(fn(array $error): string => $this->translator->translate($error[0], $error[1], $locale), $found['errors']),
            ];
        }
        foreach ($records as $slug => $record) {
            $list[] = [
                'slug' => $slug, 'valid' => false, 'name' => $slug, 'description' => '', 'author' => '', 'version' => '',
                'installed_version' => $record->version, 'status' => $record->status, 'signature' => $record->signatureStatus,
                'capabilities' => [], 'upgradable' => false, 'modified' => false, 'last_error' => $record->lastError,
                'files_missing' => true, 'errors' => [], 'registry' => $listed[$slug] ?? null,
            ];
        }

        return $this->page->render($request, 'admin/extensions/index.html.twig', [
            'page_title' => 'extensions.title',
            'tab' => 'installed',
            'plugins' => $list,
            'policy' => $this->policy->mode(),
            'install_allowed' => $this->policy->allowsInstall(),
            'upload_allowed' => $this->policy->allowsUpload(),
            'safe_mode' => $this->safeMode->enabled(),
        ]);
    }

    /** The upload form. It asks for the password first, so the file is not lost to the sudo prompt. */
    public function uploadForm(ServerRequestInterface $request): ResponseInterface
    {
        if (($redirect = $this->page->requireSudo($request, self::PATH . '/upload')) !== null) {
            return $redirect;
        }

        return $this->uploadPage($request, ['type' => $this->page->query($request, 'type') === PackageUploader::THEME ? PackageUploader::THEME : PackageUploader::PLUGIN]);
    }

    public function upload(ServerRequestInterface $request): ResponseInterface
    {
        if (($redirect = $this->page->requireSudo($request, self::PATH . '/upload')) !== null) {
            return $redirect;
        }
        $type = $this->page->input($request, 'type');
        $values = ['type' => $type];
        if (!in_array($type, [PackageUploader::PLUGIN, PackageUploader::THEME], true)) {
            return $this->uploadPage($request, $values, ['type' => 'extensions.error.upload_type'], 422);
        }
        $file = $request->getUploadedFiles()['package'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() === UPLOAD_ERR_NO_FILE) {
            return $this->uploadPage($request, $values, ['package' => 'extensions.error.upload_missing'], 422);
        }
        if ($file->getError() !== UPLOAD_ERR_OK) {
            $key = in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'extensions.error.archive_too_large' : 'extensions.error.upload_failed';

            return $this->uploadPage($request, $values, ['package' => $key], 422, ['limit' => (string) (PackageArchive::MAX_ARCHIVE_BYTES / 1024 / 1024)]);
        }
        $directory = $this->paths->storage('tmp');
        if (!is_dir($directory)) {
            @mkdir($directory, 0o700, true);
        }
        $temporary = $directory . '/upload-' . bin2hex(random_bytes(16));
        try {
            $file->moveTo($temporary);
            $package = $this->uploader->upload($temporary, $type);
        } catch (ExtensionException $e) {
            return $this->uploadPage($request, $values, ['package' => $e->key], 422, $e->params);
        } catch (\RuntimeException $e) {
            if ($e instanceof AuthorizationException) {
                throw $e;
            }
            @unlink($temporary);

            return $this->uploadPage($request, $values, ['package' => 'extensions.error.upload_failed'], 422);
        }
        $this->page->flash($request, 'success', 'extensions.uploaded.' . $package->type, ['slug' => $package->slug, 'version' => $package->version]);

        return $this->page->redirect($request, $package->type === PackageUploader::THEME ? '/admin/themes' : self::PATH);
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
     * @param array<string, string> $values
     * @param array<string, string> $errors field => translation key
     * @param array<string, string> $params for the error messages
     */
    private function uploadPage(ServerRequestInterface $request, array $values, array $errors = [], int $status = 200, array $params = []): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $messages = [];
        foreach ($errors as $field => $key) {
            $messages[$field] = $this->translator->translate($key, $params + ['limit' => (string) (PackageArchive::MAX_ARCHIVE_BYTES / 1024 / 1024)], $locale);
        }

        return $this->page->render($request, 'admin/extensions/upload.html.twig', [
            'page_title' => 'extensions.upload.title',
            'values' => $values,
            'errors' => $messages,
            'allowed' => $this->policy->allowsUpload(),
            'policy' => $this->policy->mode(),
            'max_size' => PackageArchive::MAX_ARCHIVE_BYTES,
        ], $status);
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
