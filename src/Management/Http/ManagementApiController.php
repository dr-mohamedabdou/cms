<?php

declare(strict_types=1);

namespace Cms\Management\Http;

use Cms\Backup\Backup;
use Cms\Backup\BackupRepository;
use Cms\Contracts\Platform\LicenseProviderInterface;
use Cms\Contracts\Site\SiteContext;
use Cms\Database\Connection;
use Cms\Extension\ExtensionRecord;
use Cms\Extension\ExtensionRepository;
use Cms\Foundation\Version;
use Cms\Health\CheckResult;
use Cms\Health\HealthService;
use Cms\Http\Response\Responses;
use Cms\Management\PairingService;
use Cms\Management\Peer;
use Cms\Platform\Identity\IdentityService;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * The read-only endpoints of management API v1 (scope `monitor`) and the
 * platform-initiated unpairing. ManagementMiddleware has verified the
 * request before any of these run.
 *
 * @internal
 */
final readonly class ManagementApiController
{
    private const int RECENT_BACKUPS = 10;

    public function __construct(
        private IdentityService $identity,
        private HealthService $health,
        private BackupRepository $backups,
        private ExtensionRepository $extensions,
        private LicenseProviderInterface $license,
        private PairingService $pairing,
        private SiteContext $site,
        private Connection $db,
        private Responses $responses,
    ) {}

    public function identity(ServerRequestInterface $request): ResponseInterface
    {
        $identity = $this->identity->current();

        return $this->responses->json([
            'installation_uuid' => $identity->uuid,
            'public_key' => $identity->publicKeyBase64(),
            'key_fingerprint' => $identity->publicKeyFingerprint(),
            'core_version' => Version::CORE,
            'schema_version' => $identity->schemaVersion,
            'environment' => $identity->environment,
            'installed_at' => self::time($identity->installedAt),
            'site_name' => $this->site->name,
            'base_url' => $this->site->baseUrl,
        ]);
    }

    public function health(ServerRequestInterface $request): ResponseInterface
    {
        $report = $this->health->run();
        $checks = [];
        foreach ($report->checks as $check) {
            $checks[$check->name] = self::check($check);
        }

        return $this->responses->json([
            'status' => $report->status()->value,
            'checked_at' => self::time($report->checkedAt),
            'installation' => $this->identity->current()->uuid,
            'checks' => $checks,
        ]);
    }

    public function versions(ServerRequestInterface $request): ResponseInterface
    {
        return $this->responses->json([
            'core' => Version::CORE,
            'schema' => $this->identity->current()->schemaVersion,
            'php' => PHP_VERSION,
            'database' => ['server' => $this->db->serverVersion()],
            'plugins' => self::extensions($this->extensions->all('plugin')),
            'themes' => self::extensions($this->extensions->all('theme')),
        ]);
    }

    public function backups(ServerRequestInterface $request): ResponseInterface
    {
        $last = $this->backups->latestSucceeded();

        return $this->responses->json([
            'last_succeeded' => $last?->toArray(),
            'recent' => array_map(static fn(Backup $backup): array => $backup->toArray(), $this->backups->all(self::RECENT_BACKUPS)),
        ]);
    }

    public function license(ServerRequestInterface $request): ResponseInterface
    {
        $status = $this->license->status();

        return $this->responses->json([
            'state' => $status->state->value,
            'edition' => $status->edition,
            'license_id' => $status->licenseId,
            'licensee' => $status->licensee,
            'features' => $status->features,
            'valid_until' => $status->validUntil === null ? null : self::time($status->validUntil),
        ]);
    }

    public function unpair(ServerRequestInterface $request): ResponseInterface
    {
        $peer = $request->getAttribute(ManagementMiddleware::PEER);
        if (!$peer instanceof Peer) {
            return $this->responses->problem(404, 'Not Found');
        }
        $this->pairing->unpairSelf($peer);

        return $this->responses->empty(204);
    }

    /**
     * @param array<string, ExtensionRecord> $records
     *
     * @return list<array{slug: string, version: string, status: string}>
     */
    private static function extensions(array $records): array
    {
        $list = [];
        foreach ($records as $record) {
            $list[] = ['slug' => $record->slug, 'version' => $record->version, 'status' => $record->status];
        }

        return $list;
    }

    /**
     * @return array{status: string, message: string, value: int|float|string|null}
     */
    private static function check(CheckResult $check): array
    {
        return ['status' => $check->status->value, 'message' => $check->message, 'value' => $check->value];
    }

    private static function time(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
