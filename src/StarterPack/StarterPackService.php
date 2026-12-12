<?php

declare(strict_types=1);

namespace Cms\StarterPack;

use Cms\Auth\User\UserRepository;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\TrashService;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\ActorType;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Extension\ExtensionException;
use Cms\Extension\ExtensionPermissions;
use Cms\Extension\ExtensionRecord;
use Cms\Extension\ExtensionRepository;
use Cms\Security\ActorContext;
use Cms\Settings\SettingDefinition;
use Cms\Settings\SettingsService;
use Cms\Settings\SettingType;
use Psr\Clock\ClockInterface;

/**
 * Starter packs (ADR-029): list, apply once, and move a pack's sample
 * content to the trash. Every step needs `extensions.manage`.
 */
final readonly class StarterPackService
{
    public const string NAMESPACE = 'core.starter_packs';

    public function __construct(
        private PackLoader $loader,
        private PackApplier $applier,
        private ExtensionRepository $records,
        private ContentItemRepository $items,
        private TrashService $trash,
        private SettingsService $settings,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private ActorContext $actors,
        private UserRepository $users,
        private ClockInterface $clock,
    ) {}

    /**
     * `pending` is the pack chosen in the installer and not applied yet:
     * {"slug": "...", "sample": true}.
     *
     * @return list<SettingDefinition>
     */
    public static function definitions(): array
    {
        return [new SettingDefinition(self::NAMESPACE, 'pending', SettingType::Json, [])];
    }

    /**
     * Every pack in extensions/starter-packs, with its record when applied
     * and the reason when it cannot be read.
     *
     * @return list<array{slug: string, pack: ?Pack, error: ?ExtensionException, record: ?ExtensionRecord, samples: int}>
     *
     * @throws AuthorizationException
     */
    public function packs(): array
    {
        $this->authorizer->authorize(ExtensionPermissions::MANAGE);
        $records = $this->records->all('starter_pack');
        $packs = [];
        foreach ($this->loader->slugs() as $slug) {
            $pack = null;
            $error = null;
            try {
                $pack = $this->loader->load($slug);
            } catch (ExtensionException $e) {
                $error = $e;
            }
            $packs[] = [
                'slug' => $slug,
                'pack' => $pack,
                'error' => $error,
                'record' => $records[$slug] ?? null,
                'samples' => isset($records[$slug]) ? count($this->items->uuidsWithSourceTag('starter-pack:' . $slug . ':sample')) : 0,
            ];
        }

        return $packs;
    }

    /**
     * @throws ExtensionException
     * @throws AuthorizationException
     */
    public function load(string $slug): Pack
    {
        $this->authorizer->authorize(ExtensionPermissions::MANAGE);

        return $this->loader->load($slug);
    }

    /**
     * Applies a pack. A pack is applied once; applying it again is refused.
     *
     * @throws ExtensionException
     * @throws AuthorizationException
     * @throws \Throwable from the services the pack goes through; nothing is kept
     */
    public function apply(string $slug, bool $samples): PackReport
    {
        $this->authorizer->authorize(ExtensionPermissions::MANAGE);
        if ($this->records->find('starter_pack', $slug) !== null) {
            throw new ExtensionException('packs.error.already_applied', ['pack' => $slug]);
        }
        $pack = $this->loader->load($slug);
        $report = new PackReport();
        $this->applier->apply($pack, $samples, $report, $this->currentUserId(), $this->clock->now());
        $this->audit->record('starter_pack.applied', 'starter_pack', $slug, [
            'version' => $pack->version,
            'samples' => $samples,
            'created' => $report->created,
            'notes' => array_column($report->notes, 'key'),
        ]);
        if (($this->pending()['slug'] ?? null) === $slug) {
            $this->settings->setMany(self::NAMESPACE, ['pending' => []], ExtensionPermissions::MANAGE);
        }

        return $report;
    }

    /**
     * Moves the sample content of an applied pack to the trash (it can be
     * restored from there). Returns how many items were moved.
     *
     * @throws ExtensionException
     * @throws AuthorizationException
     */
    public function removeSamples(string $slug): int
    {
        $this->authorizer->authorize(ExtensionPermissions::MANAGE);
        if ($this->records->find('starter_pack', $slug) === null) {
            throw new ExtensionException('packs.error.not_applied', ['pack' => $slug]);
        }
        $count = 0;
        foreach ($this->items->uuidsWithSourceTag('starter-pack:' . $slug . ':sample') as $uuid) {
            $this->trash->trash($uuid);
            ++$count;
        }
        $this->audit->record('starter_pack.samples_removed', 'starter_pack', $slug, ['count' => $count]);

        return $count;
    }

    /**
     * The pack chosen during installation and not applied yet.
     *
     * @return array{slug: string, sample: bool}|null
     */
    public function pending(): ?array
    {
        $value = $this->settings->get(self::NAMESPACE, 'pending');
        if (!is_array($value) || !is_string($value['slug'] ?? null) || preg_match(PackLoader::SLUG, $value['slug']) !== 1) {
            return null;
        }
        if ($this->records->find('starter_pack', $value['slug']) !== null) {
            return null;
        }

        return ['slug' => $value['slug'], 'sample' => ($value['sample'] ?? false) === true];
    }

    /**
     * Forgets the pack chosen during installation.
     *
     * @throws AuthorizationException
     */
    public function dismissPending(): void
    {
        $this->settings->setMany(self::NAMESPACE, ['pending' => []], ExtensionPermissions::MANAGE);
        $this->audit->record('starter_pack.pending_dismissed', 'starter_pack', 'pending');
    }

    /** Whether the site already has content (applying a pack then warns). */
    public function siteHasContent(): bool
    {
        return $this->items->countUntrashed() > 0;
    }

    private function currentUserId(): ?int
    {
        $actor = $this->actors->actor();

        return $actor->type === ActorType::User && $actor->id !== null ? $this->users->findByUuid($actor->id)?->id : null;
    }
}
