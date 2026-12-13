<?php

declare(strict_types=1);

namespace Cms\Api\Idempotency;

use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * A hash of what makes two requests "the same" for Idempotency-Key: the
 * method, path, query, body and any uploaded files (name, type and
 * contents). Headers other than the body's are not part of it.
 *
 * @internal
 */
final class RequestFingerprint
{
    public static function of(ServerRequestInterface $request): string
    {
        $context = hash_init('sha256');
        hash_update($context, $request->getMethod() . "\n" . $request->getUri()->getPath() . '?' . $request->getUri()->getQuery() . "\n");
        hash_update($context, self::stream($request->getBody()) . "\n");
        $parsed = $request->getParsedBody();
        hash_update($context, (is_array($parsed) ? json_encode($parsed, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES) : '') . "\n");
        foreach (self::files($request->getUploadedFiles()) as $field => $file) {
            hash_update($context, $field . "\0" . ($file->getClientFilename() ?? '') . "\0" . ($file->getClientMediaType() ?? '') . "\0" . ($file->getError() === UPLOAD_ERR_OK ? self::stream($file->getStream()) : 'error:' . $file->getError()) . "\n");
        }

        return hash_final($context);
    }

    private static function stream(StreamInterface $stream): string
    {
        if (!$stream->isSeekable()) {
            return 'unseekable';
        }
        $stream->rewind();
        $context = hash_init('sha256');
        while (!$stream->eof()) {
            $chunk = $stream->read(65536);
            if ($chunk === '') {
                break;
            }
            hash_update($context, $chunk);
        }
        $stream->rewind();

        return hash_final($context);
    }

    /**
     * @param array<mixed> $files
     *
     * @return array<string, UploadedFileInterface>
     */
    private static function files(array $files, string $prefix = ''): array
    {
        $flat = [];
        foreach ($files as $name => $file) {
            $field = $prefix === '' ? (string) $name : $prefix . '[' . $name . ']';
            if ($file instanceof UploadedFileInterface) {
                $flat[$field] = $file;
            } elseif (is_array($file)) {
                $flat += self::files($file, $field);
            }
        }
        ksort($flat);

        return $flat;
    }
}
