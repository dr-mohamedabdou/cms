<?php

declare(strict_types=1);

namespace Cms\Api\Http;

use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\HttpException;
use Cms\Http\Response\Responses;
use Cms\Media\MediaAccess;
use Cms\Media\MediaPermissions;
use Cms\Media\MediaPresenter;
use Cms\Media\MediaQuery;
use Cms\Media\MediaRepository;
use Cms\Media\MediaService;
use Cms\Media\MediaStorage;
use Cms\Media\Upload\FileType;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * /api/v1/media: the media library (media:read) and single-file uploads
 * (media:write) through the same validation pipeline as the admin.
 * Private files are listed only with media.private.
 */
final readonly class MediaController
{
    public function __construct(
        private ApiRequest $api,
        private Responses $responses,
        private MediaRepository $media,
        private MediaService $service,
        private MediaStorage $storage,
        private MediaPresenter $presenter,
        private MediaAccess $access,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $language = $this->api->language($request);
        $page = $this->api->page($request);
        $kind = $this->api->query($request, 'kind');
        if ($kind !== '' && !in_array($kind, FileType::KINDS, true)) {
            throw new HttpException(400, 'Unknown kind.');
        }
        $result = $this->media->list(new MediaQuery(
            search: mb_substr($this->api->query($request, 'q'), 0, 100),
            kind: $kind === '' ? null : $kind,
            disk: $this->access->can(MediaPermissions::PRIVATE) ? null : MediaStorage::PUBLIC,
            limit: $page['limit'],
            offset: $page['offset'],
        ));
        $data = array_map(fn($item): array => $this->present($item, $language), $result['items']);

        return $this->responses->json([
            'data' => $data,
            'meta' => ['language' => $language, 'total' => $result['total'], 'next_cursor' => ApiRequest::nextCursor($page['offset'], $page['limit'], $result['total'])],
        ]);
    }

    public function upload(ServerRequestInterface $request): ResponseInterface
    {
        $file = $request->getUploadedFiles()['file'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() === UPLOAD_ERR_NO_FILE) {
            throw ValidationException::single('file', 'validation.media.missing');
        }
        if ($file->getError() !== UPLOAD_ERR_OK) {
            throw ValidationException::single('file', in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) ? 'validation.media.too_large' : 'validation.media.failed');
        }
        $body = $request->getParsedBody();
        $options = [];
        foreach (['disk'] as $key) {
            $value = is_array($body) ? ($body[$key] ?? null) : null;
            if (is_string($value)) {
                $options[$key] = $value;
            }
        }
        $temporary = $this->storage->temporaryFile();
        $file->moveTo($temporary);
        $item = $this->service->upload($temporary, $file->getClientFilename() ?? 'upload', $options);

        return $this->responses->json(['data' => $this->present($item, $this->api->language($request))], 201);
    }

    /**
     * @return array<string, mixed>
     */
    private function present(\Cms\Media\MediaItem $item, string $language): array
    {
        $view = $this->presenter->present($item, $language);
        unset($view['srcset'], $view['has_alt']);

        return $view;
    }
}
