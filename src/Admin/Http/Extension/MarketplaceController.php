<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Extension;

use Cms\Admin\Http\AdminPage;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Extension\ExtensionException;
use Cms\Extension\Marketplace\ExtensionUpdates;
use Cms\Extension\Marketplace\IndexParser;
use Cms\Extension\Marketplace\IndexSignature;
use Cms\Extension\Marketplace\InstalledStatus;
use Cms\Extension\Marketplace\MarketplaceInstaller;
use Cms\Extension\Marketplace\RegistryCatalogue;
use Cms\Extension\Marketplace\RegistryConfig;
use Cms\Extension\Marketplace\RegistryPackage;
use Cms\Extension\Marketplace\RegistryService;
use Cms\Extension\Marketplace\RegistryVersion;
use Cms\Extension\Package\InstallPolicy;
use Cms\Extension\Package\PackageArchive;
use Cms\Foundation\Paths;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * System → Extensions → Browse, a package's page, and Registries (ADR-044):
 * what the configured registries list, installing and updating from them,
 * and refreshing or uploading their indexes. `extensions.manage`; every
 * change asks for the password again.
 */
final readonly class MarketplaceController
{
    private const string PATH = '/admin/extensions/marketplace';
    private const int PER_PAGE = 20;

    public function __construct(
        private AdminPage $page,
        private RegistryConfig $config,
        private RegistryCatalogue $catalogue,
        private RegistryService $registries,
        private ExtensionUpdates $updates,
        private MarketplaceInstaller $installer,
        private InstallPolicy $policy,
        private Paths $paths,
    ) {}

    public function browse(ServerRequestInterface $request): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $search = mb_strtolower($this->page->query($request, 'q'));
        $kind = $this->page->query($request, 'kind');
        $kind = in_array($kind, ['plugin', 'theme'], true) ? $kind : '';
        $installed = $this->installedByKey();

        $list = [];
        $seen = [];
        foreach ($this->catalogue->indexes() as $registry => $index) {
            foreach ($index->packages as $key => $package) {
                if (isset($seen[$key]) || ($kind !== '' && $package->type !== $kind)) {
                    continue;
                }
                $seen[$key] = true;
                if ($search !== '' && !str_contains(mb_strtolower($package->slug . ' ' . $package->label($locale) . ' ' . $package->description($locale) . ' ' . $package->vendor), $search)) {
                    continue;
                }
                $list[] = ['registry' => $registry, 'package' => $package, 'name' => mb_strtolower($package->label($locale))];
            }
        }
        usort($list, static fn(array $a, array $b): int => [$a['name'], $a['package']->type, $a['package']->slug] <=> [$b['name'], $b['package']->type, $b['package']->slug]);
        $pagination = $this->page->pagination($request, count($list), ['q' => $this->page->query($request, 'q'), 'kind' => $kind], self::PER_PAGE);

        return $this->page->render($request, 'admin/extensions/marketplace.html.twig', [
            'page_title' => 'marketplace.title',
            'tab' => 'browse',
            'packages' => array_map(
                fn(array $entry): array => $this->summary($entry['registry'], $entry['package'], $installed[$entry['package']->type . ':' . $entry['package']->slug] ?? null, $locale),
                array_slice($list, $pagination['offset'], $pagination['limit']),
            ),
            'pagination' => $pagination,
            'search' => $this->page->query($request, 'q'),
            'kind' => $kind,
            'configured' => $this->config->sources() !== [],
            'has_index' => $this->catalogue->indexes() !== [],
            'updates' => array_map(fn(InstalledStatus $status): array => $this->installedRow($status, $locale), $this->updates->available()),
            'notices' => array_map(fn(InstalledStatus $status): array => $this->installedRow($status, $locale), $this->updates->notices()),
            'allowed' => $this->installer->allowed(),
            'policy' => $this->policy->mode(),
        ]);
    }

    public function plugin(ServerRequestInterface $request): ResponseInterface
    {
        return $this->show($request, 'plugin', $this->page->parameter($request, 'plugin'));
    }

    public function theme(ServerRequestInterface $request): ResponseInterface
    {
        return $this->show($request, 'theme', $this->page->parameter($request, 'theme'));
    }

    public function installPlugin(ServerRequestInterface $request): ResponseInterface
    {
        return $this->change($request, 'plugin', $this->page->parameter($request, 'plugin'), false);
    }

    public function installTheme(ServerRequestInterface $request): ResponseInterface
    {
        return $this->change($request, 'theme', $this->page->parameter($request, 'theme'), false);
    }

    public function updatePlugin(ServerRequestInterface $request): ResponseInterface
    {
        return $this->change($request, 'plugin', $this->page->parameter($request, 'plugin'), true);
    }

    public function updateTheme(ServerRequestInterface $request): ResponseInterface
    {
        return $this->change($request, 'theme', $this->page->parameter($request, 'theme'), true);
    }

    public function registries(ServerRequestInterface $request): ResponseInterface
    {
        return $this->page->render($request, 'admin/extensions/registries.html.twig', [
            'page_title' => 'marketplace.registries.title',
            'tab' => 'registries',
            'registries' => array_map(static function (array $row): array {
                $row['built'] = $row['built_at'] === null ? null : new \DateTimeImmutable($row['built_at']);
                $row['accepted'] = $row['accepted_at'] === null ? null : new \DateTimeImmutable($row['accepted_at'], new \DateTimeZone('UTC'));
                $row['attempted'] = $row['last_attempt_at'] === null ? null : new \DateTimeImmutable($row['last_attempt_at'], new \DateTimeZone('UTC'));

                return $row;
            }, $this->registries->status()),
            'invalid' => $this->config->invalid(),
            'max_size' => IndexParser::MAX_BYTES,
        ]);
    }

    public function refresh(ServerRequestInterface $request): ResponseInterface
    {
        if (($redirect = $this->page->requireSudo($request, self::PATH . '/registries')) !== null) {
            return $redirect;
        }
        $failed = 0;
        $results = $this->registries->refresh();
        foreach ($results as $name => $result) {
            if ($result instanceof ExtensionException) {
                $failed++;
                $this->page->flash($request, 'danger', $result->key, $result->params + ['registry' => $name]);
            }
        }
        if ($results !== [] && $failed === 0) {
            $this->page->flash($request, 'success', 'marketplace.refreshed', ['count' => (string) count($results)]);
        }

        return $this->page->redirect($request, self::PATH . '/registries');
    }

    public function import(ServerRequestInterface $request): ResponseInterface
    {
        if (($redirect = $this->page->requireSudo($request, self::PATH . '/registries')) !== null) {
            return $redirect;
        }
        $name = $this->page->parameter($request, 'registry');
        $files = $request->getUploadedFiles();
        $index = self::read($files['index'] ?? null, IndexParser::MAX_BYTES);
        $signature = self::read($files['signature'] ?? null, IndexSignature::MAX_BYTES);
        if ($index === null || $signature === null) {
            $this->page->flash($request, 'danger', 'marketplace.error.import_files', ['registry' => $name]);

            return $this->page->redirect($request, self::PATH . '/registries');
        }
        try {
            $accepted = $this->registries->import($name, $index, $signature);
            $this->page->flash($request, 'success', 'marketplace.imported', ['registry' => $name, 'serial' => (string) $accepted->serial]);
        } catch (ExtensionException $e) {
            $this->page->flash($request, 'danger', $e->key, $e->params + ['registry' => $name]);
        }

        return $this->page->redirect($request, self::PATH . '/registries');
    }

    private function show(ServerRequestInterface $request, string $type, string $slug): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $found = $this->catalogue->find($type, $slug);
        if ($found === null) {
            return $this->page->render($request, 'admin/extensions/marketplace-missing.html.twig', ['page_title' => 'marketplace.missing.title', 'tab' => 'browse'], 404);
        }
        $package = $found['package'];
        $status = $this->installedByKey()[$type . ':' . $slug] ?? null;
        $installed = $status?->version;
        $versions = [];
        $choices = [];
        foreach ($package->versions as $version) {
            $compatible = ExtensionUpdates::compatible($version);
            $usable = !$version->isYanked() && $compatible && ($installed === null || version_compare($version->version, $installed, '>'));
            if ($usable) {
                $choices[] = $version->version;
            }
            $versions[] = $this->versionRow($version, $locale) + ['compatible' => $compatible, 'installed' => $version->version === $installed];
        }

        return $this->page->render($request, 'admin/extensions/marketplace-package.html.twig', [
            'page_title' => 'marketplace.package.title',
            'page_title_params' => ['name' => $package->label($locale)],
            'tab' => 'browse',
            'registry' => $found['registry'],
            'package' => [
                'type' => $package->type,
                'slug' => $package->slug,
                'name' => $package->label($locale),
                'summary' => $package->description($locale),
                'vendor' => $package->vendor,
                'homepage' => $package->homepage,
            ],
            'installed' => $status === null ? null : $this->installedRow($status, $locale),
            'versions' => $versions,
            'choices' => $choices,
            'action' => $installed === null ? 'install' : 'update',
            'allowed' => $this->installer->allowed(),
            'policy' => $this->policy->mode(),
            'max_size' => PackageArchive::MAX_ARCHIVE_BYTES,
        ]);
    }

    private function change(ServerRequestInterface $request, string $type, string $slug, bool $update): ResponseInterface
    {
        $back = self::PATH . '/' . $type . '/' . $slug;
        if (($redirect = $this->page->requireSudo($request, $back)) !== null) {
            return $redirect;
        }
        $version = $this->page->input($request, 'version');
        $file = $request->getUploadedFiles()['package'] ?? null;
        $archive = null;
        if ($file instanceof UploadedFileInterface && $file->getError() !== UPLOAD_ERR_NO_FILE) {
            if ($file->getError() !== UPLOAD_ERR_OK) {
                $this->page->flash($request, 'danger', in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'extensions.error.archive_too_large' : 'extensions.error.upload_failed', ['limit' => (string) (PackageArchive::MAX_ARCHIVE_BYTES / 1024 / 1024)]);

                return $this->page->redirect($request, $back);
            }
            $directory = $this->paths->storage('tmp');
            if (!is_dir($directory)) {
                @mkdir($directory, 0o700, true);
            }
            $archive = $directory . '/marketplace-' . bin2hex(random_bytes(16));
            try {
                $file->moveTo($archive);
            } catch (\RuntimeException) {
                $this->page->flash($request, 'danger', 'extensions.error.upload_failed');

                return $this->page->redirect($request, $back);
            }
        }
        try {
            $result = $update
                ? $this->installer->update($type, $slug, $version === '' ? null : $version, $archive, $this->page->input($request, 'backup') === '1' || $type === 'theme')
                : $this->installer->install($type, $slug, $version === '' ? null : $version, $archive);
        } catch (ExtensionException $e) {
            $this->page->flash($request, 'danger', $e->key, $e->params + ['slug' => $slug]);

            return $this->page->redirect($request, $back);
        } catch (\RuntimeException $e) {
            if ($e instanceof AuthorizationException) {
                throw $e;
            }
            if ($archive !== null) {
                @unlink($archive);
            }
            $this->page->flash($request, 'danger', 'marketplace.error.update_failed', ['slug' => $slug, 'message' => mb_substr($e->getMessage(), 0, 300)]);

            return $this->page->redirect($request, $back);
        }
        $params = ['slug' => $result->slug, 'version' => $result->version, 'from' => (string) $result->from];
        $this->page->flash($request, 'success', 'marketplace.' . ($update ? 'updated' : 'installed') . '.' . $result->type, $params);
        if ($result->deactivated) {
            $this->page->flash($request, 'warning', 'marketplace.deactivated', $params);
        }

        return $this->page->redirect($request, $result->type === 'theme' ? '/admin/themes' : '/admin/extensions');
    }

    /**
     * @return array<string, InstalledStatus> "{type}:{slug}" => status
     */
    private function installedByKey(): array
    {
        $installed = [];
        foreach ($this->updates->all() as $status) {
            $installed[$status->type . ':' . $status->slug] = $status;
        }

        return $installed;
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(string $registry, RegistryPackage $package, ?InstalledStatus $status, string $locale): array
    {
        $latest = ExtensionUpdates::newest($package, '0.0.0-0');

        return [
            'type' => $package->type,
            'slug' => $package->slug,
            'name' => $package->label($locale),
            'summary' => $package->description($locale),
            'vendor' => $package->vendor,
            'registry' => $registry,
            'latest' => $latest === null ? null : $this->versionRow($latest, $locale),
            'installed' => $status?->version,
            'update' => $status?->update?->version,
            'withdrawn' => $status !== null && $status->needsAttention(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function versionRow(RegistryVersion $version, string $locale): array
    {
        $yank = $version->yank;

        return [
            'version' => $version->version,
            'released' => $version->releasedAt,
            'reviewed' => $version->reviewedAt,
            'findings_accepted' => $version->findingsAccepted,
            'requires_cms' => $version->requiresCms,
            'requires_php' => $version->requiresPhp,
            'capabilities' => $version->capabilities,
            'size' => $version->size,
            'key_id' => $version->keyId,
            'checksum' => $version->checksum,
            'yank' => $yank === null ? null : [
                'reason' => $yank->reason,
                'severity' => $yank->severity,
                'text' => $yank->text($locale),
                'fixed_in' => $yank->fixedIn,
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function installedRow(InstalledStatus $status, string $locale): array
    {
        $yank = $status->yank();

        return [
            'type' => $status->type,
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

    private static function read(mixed $file, int $max): ?string
    {
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK || ($file->getSize() ?? 0) > $max) {
            return null;
        }
        try {
            $stream = $file->getStream();
            $content = $stream->getContents();
        } catch (\RuntimeException) {
            return null;
        }

        return $content === '' || strlen($content) > $max ? null : $content;
    }
}
