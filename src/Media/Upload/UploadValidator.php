<?php

declare(strict_types=1);

namespace Cms\Media\Upload;

use Cms\Contracts\Validation\ValidationException;
use Cms\Media\MediaConfig;

/**
 * The checks before a file is stored (ADR-026): size, extension allow-list,
 * content sniffing with finfo and a check of the file's own bytes. Images are
 * then re-encoded by ImageProcessor.
 *
 * @internal
 */
final readonly class UploadValidator
{
    public function __construct(private MediaConfig $config) {}

    /**
     * @throws ValidationException errors under `file`
     */
    public function validate(string $path, string $originalName): FileType
    {
        if (!is_file($path) || is_link($path)) {
            throw ValidationException::single('file', 'validation.media.missing');
        }
        $size = filesize($path);
        if ($size === false || $size === 0) {
            throw ValidationException::single('file', 'validation.media.empty');
        }
        if ($size > $this->config->maxUploadBytes) {
            throw ValidationException::single('file', 'validation.media.too_large');
        }
        $name = self::displayName($originalName);
        $extension = self::extension($name);
        $type = $extension === null ? null : ($this->config->types[$extension] ?? null);
        if ($type === null) {
            throw ValidationException::single('file', 'validation.media.extension');
        }
        if (!class_exists(\finfo::class)) {
            throw ValidationException::single('file', 'validation.media.unavailable');
        }
        $sniffed = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!is_string($sniffed) || !in_array(strtolower($sniffed), $type->sniffed, true) || !($type->signature)($path)) {
            throw ValidationException::single('file', 'validation.media.mismatch');
        }
        if ($type->text && !self::isPlainText($path)) {
            throw ValidationException::single('file', 'validation.media.mismatch');
        }

        return $type;
    }

    /**
     * The client's file name as safe display text: no directories, control or
     * bidi characters; at most 255 characters. Never used as a path.
     */
    public static function displayName(string $name): string
    {
        $name = str_replace('\\', '/', $name);
        $name = substr($name, (int) strrpos('/' . $name, '/'));
        if (!mb_check_encoding($name, 'UTF-8')) {
            $name = mb_convert_encoding($name, 'UTF-8', 'UTF-8');
        }
        $name = (string) preg_replace('/[\p{Cc}\p{Cf}\x{2028}\x{2029}]/u', '', $name);
        $name = trim($name, " .\t");
        if (mb_strlen($name) > 255) {
            $extension = self::extension($name);
            $suffix = $extension === null ? '' : '.' . $extension;
            $name = mb_substr($name, 0, 255 - mb_strlen($suffix)) . $suffix;
        }

        return $name === '' ? 'file' : $name;
    }

    /** The lower-case extension after the last dot, or null. */
    public static function extension(string $name): ?string
    {
        $dot = strrpos($name, '.');
        if ($dot === false) {
            return null;
        }
        $extension = strtolower(substr($name, $dot + 1));

        return preg_match('/^[a-z0-9]{1,10}$/D', $extension) === 1 ? $extension : null;
    }

    /** UTF-8 text without NUL bytes. */
    private static function isPlainText(string $path): bool
    {
        $text = @file_get_contents($path);

        return is_string($text) && !str_contains($text, "\0") && mb_check_encoding($text, 'UTF-8');
    }
}
