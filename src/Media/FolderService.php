<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Foundation\Uid\IdGenerator;
use Psr\Clock\ClockInterface;

/**
 * Media folders (`media.edit_any`). A folder is deleted only when empty.
 */
final readonly class FolderService
{
    public function __construct(
        private MediaRepository $media,
        private MediaAccess $access,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private IdGenerator $ids,
        private ClockInterface $clock,
    ) {}

    /**
     * @param array<string, mixed> $input name, parent (folder UUID or '')
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function create(array $input): MediaFolder
    {
        $this->authorizer->authorize(MediaPermissions::EDIT_ANY);
        [$name, $parent] = $this->normalize($input, null);
        $now = $this->clock->now();
        $uuid = $this->ids->uuidBytes();
        $this->media->insertFolder(['uuid' => $uuid, 'parent_id' => $parent?->id, 'name' => $name, 'created_by' => $this->access->currentUserId(), 'created_at' => $now, 'updated_at' => $now]);
        $folder = $this->media->findFolder(IdGenerator::bytesToUuid($uuid)) ?? throw new \LogicException('The folder was not stored.');
        $this->audit->record('media.folder_created', 'media_folder', $folder->uuid, ['name' => $name]);

        return $folder;
    }

    /**
     * @param array<string, mixed> $input as for create()
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function update(string $uuid, array $input): MediaFolder
    {
        $this->authorizer->authorize(MediaPermissions::EDIT_ANY);
        $folder = $this->require($uuid);
        [$name, $parent] = $this->normalize($input, $folder);
        $this->media->updateFolder($folder->id, ['name' => $name, 'parent_id' => $parent?->id, 'updated_at' => $this->clock->now()]);
        $this->audit->record('media.folder_updated', 'media_folder', $folder->uuid, ['name' => $name]);

        return $this->require($uuid);
    }

    /**
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function delete(string $uuid): void
    {
        $this->authorizer->authorize(MediaPermissions::EDIT_ANY);
        $folder = $this->require($uuid);
        if (!$this->media->folderIsEmpty($folder->id)) {
            throw ValidationException::single('folder', 'validation.media.folder_not_empty');
        }
        $this->media->deleteFolder($folder->id);
        $this->audit->record('media.folder_deleted', 'media_folder', $folder->uuid, ['name' => $folder->name]);
    }

    public function require(string $uuid): MediaFolder
    {
        return $this->media->findFolder($uuid) ?? throw ValidationException::single('folder', 'validation.media.folder');
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{0: string, 1: ?MediaFolder}
     *
     * @throws ValidationException
     */
    private function normalize(array $input, ?MediaFolder $folder): array
    {
        $errors = [];
        $name = is_string($input['name'] ?? null) ? trim($input['name']) : '';
        if ($name === '') {
            $errors['name'] = 'validation.required';
        } elseif (mb_strlen($name) > 191 || preg_match('/[\p{Cc}\/\\\\\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $name) === 1) {
            $errors['name'] = 'validation.media.folder_name';
        }
        $parent = null;
        $parentUuid = is_string($input['parent'] ?? null) ? trim($input['parent']) : '';
        if ($parentUuid !== '') {
            $parent = $this->media->findFolder($parentUuid);
            if ($parent === null || ($folder !== null && $this->media->isSelfOrDescendant($parent->id, $folder->id))) {
                $errors['parent'] = 'validation.media.folder_parent';
                $parent = null;
            } elseif ($this->media->folderDepth($parent->id) >= MediaFolder::MAX_DEPTH) {
                $errors['parent'] = 'validation.media.folder_depth';
            }
        }
        if (!isset($errors['name']) && !isset($errors['parent']) && $this->media->folderNameTaken($parent?->id, $name, $folder?->id)) {
            $errors['name'] = 'validation.media.folder_taken';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return [$name, $parent];
    }
}
