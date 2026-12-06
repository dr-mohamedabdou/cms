<?php

declare(strict_types=1);

namespace Cms\Platform;

use Cms\Contracts\Platform\BackupProviderInterface;
use Cms\Contracts\Platform\LicenseProviderInterface;
use Cms\Contracts\Platform\ManagementClientInterface;
use Cms\Contracts\Platform\UpdateProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Platform\Backup\NullBackupProvider;
use Cms\Platform\Identity\IdentityKeyReencryptor;
use Cms\Platform\Identity\IdentityRepository;
use Cms\Platform\Identity\IdentityService;
use Cms\Platform\License\LocalLicenseProvider;
use Cms\Platform\Management\NullManagementClient;
use Cms\Platform\Update\ManualUpdateProvider;
use Cms\Security\Crypto\ReencryptorProviderInterface;

use function DI\autowire;
use function DI\get;

/**
 * Release 1 bindings for the platform seams (ARCHITECTURE.md §7). Release 3
 * replaces bindings here; callers depend only on the contracts.
 */
final class PlatformServiceProvider implements ServiceProviderInterface, ReencryptorProviderInterface
{
    public function definitions(): array
    {
        return [
            IdentityRepository::class => autowire(),
            IdentityService::class => autowire(),
            LicenseProviderInterface::class => get(LocalLicenseProvider::class),
            UpdateProviderInterface::class => get(ManualUpdateProvider::class),
            BackupProviderInterface::class => get(NullBackupProvider::class),
            ManagementClientInterface::class => get(NullManagementClient::class),
        ];
    }

    public function reencryptors(): array
    {
        return [IdentityKeyReencryptor::class];
    }
}
