<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Event\DomainEvent;
use Cms\Contracts\Site\SiteContext;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Foundation\Uid\IdGenerator;
use Cms\Media\Upload\ImageProcessor;
use Cms\Media\Upload\UploadValidator;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Uploads, edits and deletes media (ADR-026).
 *
 * Upload options: `disk` (public or private), `folder` (folder UUID or '').
 * Edit input: `texts` (language => title, alt, caption) and `folder`.
 */
final readonly class MediaService
{
    public const int MAX_TITLE = 255;
    public const int MAX_ALT = 500;
    public const int MAX_CAPTION = 2000;

    public function __construct(
        private UploadValidator $validator,
        private ImageProcessor $images,
        private MediaStorage $storage,
        private MediaRepository $media,
        private MediaAccess $access,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private Connection $db,
        private IdGenerator $ids,
        private ClockInterface $clock,
        private SiteContext $site,
        private EventDispatcherInterface $events,
    ) {}

    /**
     * Stores an uploaded file. The service takes over $temporaryPath: it is
     * moved into storage or deleted, whatever the outcome.
     *
     * @param array<string, mixed> $options
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function upload(string $temporaryPath, string $originalName, array $options = []): MediaItem
    {
        $written = [];
        $uuid = $this->ids->uuidBytes();
        try {
            $this->authorizer->authorize(MediaPermissions::UPLOAD);
            $disk = is_string($options['disk'] ?? null) && $options['disk'] !== '' ? $options['disk'] : MediaStorage::PUBLIC;
            if (!in_array($disk, MediaStorage::DISKS, true)) {
                throw ValidationException::single('disk', 'validation.invalid');
            }
            if ($disk === MediaStorage::PRIVATE) {
                $this->authorizer->authorize(MediaPermissions::PRIVATE);
            }
            $folder = $this->folder($options['folder'] ?? '');
            $type = $this->validator->validate($temporaryPath, $originalName);
            $width = $height = null;
            $variants = [];
            if ($type->isImage()) {
                ['width' => $width, 'height' => $height] = $this->images->reencode($temporaryPath, $type);
                $variants = $this->images->variants($temporaryPath, $type, $width, $height);
                $written = array_column($variants, 'path');
            }
            $size = (int) filesize($temporaryPath);
            $checksum = (string) hash_file('sha256', $temporaryPath);
            $path = $this->storage->newPath($type->extension);
            $stored = [[$disk, $path]];
            $this->storage->put($temporaryPath, $disk, $path);
            $variantRows = [];
            foreach ($variants as $name => $variant) {
                $variantPath = MediaStorage::variantPath($path, $name, $variant['extension']);
                $this->storage->put($variant['path'], $disk, $variantPath);
                $stored[] = [$disk, $variantPath];
                $variantRows[] = new MediaVariant($name, $variantPath, $variant['mime'], $variant['width'], $variant['height'], $variant['size']);
            }
            $now = $this->clock->now();
            try {
                $this->db->transaction(function () use ($uuid, $disk, $path, $originalName, $type, $size, $width, $height, $checksum, $folder, $now, $variantRows): void {
                    $id = $this->media->insert([
                        'uuid' => $uuid,
                        'disk' => $disk,
                        'path' => $path,
                        'original_name' => UploadValidator::displayName($originalName),
                        'extension' => $type->extension,
                        'kind' => $type->kind,
                        'mime' => $type->mime,
                        'size' => $size,
                        'width' => $width,
                        'height' => $height,
                        'duration' => null,
                        'checksum_sha256' => $checksum,
                        'folder_id' => $folder?->id,
                        'uploaded_by' => $this->access->currentUserId(),
                        'meta' => '{}',
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    foreach ($variantRows as $variant) {
                        $this->media->insertVariant($id, $variant);
                    }
                });
            } catch (\Throwable $e) {
                foreach ($stored as [$storedDisk, $storedPath]) {
                    $this->storage->delete($storedDisk, $storedPath);
                }

                throw $e;
            }
        } finally {
            foreach ([$temporaryPath, ...$written] as $leftover) {
                if (is_file($leftover)) {
                    @unlink($leftover);
                }
            }
        }
        $item = $this->media->find(IdGenerator::bytesToUuid($uuid)) ?? throw new \LogicException('The media item was not stored.');
        $this->audit->record('media.uploaded', 'media', $item->uuid, ['name' => mb_substr($item->originalName, 0, 191), 'kind' => $item->kind, 'disk' => $item->disk, 'size' => $item->size]);
        $this->events->dispatch(new DomainEvent('media.uploaded', ['uuid' => $item->uuid, 'kind' => $item->kind, 'mime' => $item->mime]));

        return $item;
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function update(string $uuid, array $input): MediaItem
    {
        $item = $this->require($uuid);
        $this->access->assertEdit($item);
        $errors = [];
        $texts = [];
        $submitted = is_array($input['texts'] ?? null) ? $input['texts'] : [];
        foreach ($this->site->languages as $language) {
            $values = is_array($submitted[$language] ?? null) ? $submitted[$language] : [];
            $text = static fn(string $key): string => is_string($values[$key] ?? null) ? trim(str_replace("\r\n", "\n", $values[$key])) : '';
            $title = $text('title');
            $alt = $text('alt');
            $caption = $text('caption');
            foreach (['title' => [$title, self::MAX_TITLE, false], 'alt' => [$alt, self::MAX_ALT, false], 'caption' => [$caption, self::MAX_CAPTION, true]] as $key => [$value, $max, $multiline]) {
                if (mb_strlen($value) > $max) {
                    $errors['texts.' . $language . '.' . $key] = 'validation.too_long';
                } elseif (!self::isCleanText($value, $multiline)) {
                    $errors['texts.' . $language . '.' . $key] = 'validation.invalid';
                }
            }
            $texts[$language] = new MediaText($title, $alt, $caption);
        }
        // Texts in languages that are no longer enabled are kept.
        foreach ($item->texts as $language => $text) {
            $texts[$language] ??= $text;
        }
        $folder = null;
        try {
            $folder = $this->folder($input['folder'] ?? '');
        } catch (ValidationException $e) {
            $errors += $e->errors;
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $this->db->transaction(function () use ($item, $texts, $folder): void {
            $this->media->update($item->id, ['folder_id' => $folder?->id, 'updated_at' => $this->clock->now()]);
            $this->media->saveTexts($item->id, $texts);
        });
        $this->audit->record('media.updated', 'media', $item->uuid, ['name' => mb_substr($item->originalName, 0, 191)]);

        return $this->require($uuid);
    }

    /**
     * Deletes an item and its files. Refused while content uses it.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function delete(string $uuid): void
    {
        $item = $this->db->transaction(function () use ($uuid): MediaItem {
            $item = $this->require($uuid);
            $this->access->assertDelete($item);
            if ($this->media->usageCount($item->id) > 0) {
                throw ValidationException::single('media', 'validation.media.in_use');
            }
            $this->media->delete($item->id);

            return $item;
        });
        $this->storage->delete($item->disk, $item->path);
        foreach ($item->variants as $variant) {
            $this->storage->delete($item->disk, $variant->path);
        }
        $this->audit->record('media.deleted', 'media', $item->uuid, ['name' => mb_substr($item->originalName, 0, 191), 'disk' => $item->disk]);
        $this->events->dispatch(new DomainEvent('media.deleted', ['uuid' => $item->uuid]));
    }

    /**
     * The file of an item or one of its variants, for the authorized file route.
     *
     * @return array{path: string, mime: string, name: string, inline: bool}
     *
     * @throws ValidationException when the item or variant does not exist
     * @throws AuthorizationException
     */
    public function file(string $uuid, ?string $variant = null): array
    {
        $item = $this->require($uuid);
        $this->access->assertSee($item);
        $path = $item->path;
        $mime = $item->mime;
        if ($variant !== null) {
            $stored = $item->variants[$variant] ?? throw ValidationException::single('variant', 'validation.media.item');
            $path = $stored->path;
            $mime = $stored->mime;
        }
        if (!$this->storage->exists($item->disk, $path)) {
            throw ValidationException::single('media', 'validation.media.item');
        }

        return ['path' => $this->storage->absolute($item->disk, $path), 'mime' => $mime, 'name' => $item->originalName, 'inline' => $item->isImage()];
    }

    public function require(string $uuid): MediaItem
    {
        return $this->media->find($uuid) ?? throw ValidationException::single('media', 'validation.media.item');
    }

    /**
     * @throws ValidationException
     */
    private function folder(mixed $uuid): ?MediaFolder
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }

        return (is_string($uuid) ? $this->media->findFolder($uuid) : null) ?? throw ValidationException::single('folder', 'validation.media.folder');
    }

    private static function isCleanText(string $value, bool $multiline): bool
    {
        $pattern = $multiline ? '/[\x{0}-\x{9}\x{B}-\x{1F}\x{7F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u' : '/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

        return mb_check_encoding($value, 'UTF-8') && preg_match($pattern, $value) !== 1;
    }
}
