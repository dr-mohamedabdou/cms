<?php

declare(strict_types=1);

namespace Cms\Media\Upload;

use Cms\Contracts\Validation\ValidationException;
use Cms\Media\MediaConfig;

/**
 * Re-encodes uploaded images with GD and makes their variants (ADR-026).
 * Decoding and encoding again drops EXIF and GPS data, comments and anything
 * appended to the image (such as a script in a polyglot file).
 *
 * @internal
 */
final readonly class ImageProcessor
{
    /** GD keeps about four bytes per pixel, plus working copies. */
    private const int BYTES_PER_PIXEL = 6;

    private const array GD_TYPES = [
        'jpg' => IMAGETYPE_JPEG,
        'png' => IMAGETYPE_PNG,
        'gif' => IMAGETYPE_GIF,
        'webp' => IMAGETYPE_WEBP,
    ];

    public function __construct(private MediaConfig $config) {}

    public static function available(): bool
    {
        return function_exists('imagecreatefromstring') && function_exists('imagecreatetruecolor');
    }

    public function webpAvailable(): bool
    {
        return function_exists('imagewebp') && (imagetypes() & IMG_WEBP) !== 0;
    }

    /**
     * Re-encodes an image in place.
     *
     * @return array{width: int, height: int}
     *
     * @throws ValidationException errors under `file`
     */
    public function reencode(string $path, FileType $type): array
    {
        if (!self::available()) {
            throw ValidationException::single('file', 'validation.media.no_gd');
        }
        $this->write($this->open($path, $type), $path, $type->extension);
        $info = @getimagesize($path);
        if ($info === false) {
            throw ValidationException::single('file', 'validation.media.image');
        }

        return ['width' => $info[0], 'height' => $info[1]];
    }

    /**
     * Makes the configured variants that are smaller than the image, as WebP
     * when GD supports it. Each is written next to $path with the variant's
     * name; the caller moves them into storage.
     *
     * @return array<string, array{path: string, mime: string, extension: string, width: int, height: int, size: int}>
     */
    public function variants(string $path, FileType $type, int $width, int $height): array
    {
        if (!self::available() || $width < 1 || $height < 1) {
            return [];
        }
        $extension = $this->webpAvailable() ? 'webp' : $type->extension;
        $mime = $extension === 'webp' ? 'image/webp' : $type->mime;
        $variants = [];
        $image = null;
        foreach ($this->config->variants as $name => $longest) {
            if (max($width, $height) <= $longest) {
                continue;
            }
            $image ??= $this->open($path, $type);
            $scale = $longest / max($width, $height);
            $w = max(1, (int) round($width * $scale));
            $h = max(1, (int) round($height * $scale));
            $resized = $this->canvas($w, $h);
            imagecopyresampled($resized, $image, 0, 0, 0, 0, $w, $h, $width, $height);
            $target = $path . '.' . $name . '.' . $extension;
            $this->write($resized, $target, $extension);
            unset($resized);
            $variants[$name] = ['path' => $target, 'mime' => $mime, 'extension' => $extension, 'width' => $w, 'height' => $h, 'size' => (int) filesize($target)];
        }

        return $variants;
    }

    /**
     * Decodes an image after checking its header, its pixel count and the
     * memory decoding would take.
     *
     * @throws ValidationException
     */
    private function open(string $path, FileType $type): \GdImage
    {
        $info = @getimagesize($path);
        if ($info === false || $info[2] !== (self::GD_TYPES[$type->extension] ?? -1) || $info[0] < 1 || $info[1] < 1) {
            throw ValidationException::single('file', 'validation.media.image');
        }
        $pixels = $info[0] * $info[1];
        if ($pixels > $this->config->maxImagePixels) {
            throw ValidationException::single('file', 'validation.media.image_too_large');
        }
        if (!$this->memoryAllows($pixels)) {
            throw ValidationException::single('file', 'validation.media.image_memory');
        }
        try {
            $image = match ($type->extension) {
                'jpg' => @imagecreatefromjpeg($path),
                'png' => @imagecreatefrompng($path),
                'gif' => @imagecreatefromgif($path),
                'webp' => @imagecreatefromwebp($path),
                default => false,
            };
        } catch (\Throwable) {
            $image = false;
        }
        if (!$image instanceof \GdImage) {
            throw ValidationException::single('file', 'validation.media.image');
        }
        if ($type->extension === 'jpg') {
            $image = $this->orient($image, $path);
        }
        if (!imageistruecolor($image) && $type->extension !== 'gif') {
            imagepalettetotruecolor($image);
        }

        return $image;
    }

    /** Applies the EXIF orientation of a JPEG, when the exif extension is present. */
    private function orient(\GdImage $image, string $path): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $image;
        }
        try {
            $exif = @exif_read_data($path);
        } catch (\Throwable) {
            return $image;
        }
        $orientation = is_array($exif) && is_int($exif['Orientation'] ?? null) ? $exif['Orientation'] : 1;
        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }
        $rotated = imagerotate($image, $angle, 0);
        if ($rotated === false) {
            return $image;
        }
        return $rotated;
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function canvas(int $width, int $height): \GdImage
    {
        $canvas = imagecreatetruecolor($width, $height);
        if ($canvas === false) {
            throw new \RuntimeException('GD could not allocate an image.');
        }
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        $transparent = imagecolorallocatealpha($canvas, 0, 0, 0, 127);
        if ($transparent !== false) {
            imagefill($canvas, 0, 0, $transparent);
        }

        return $canvas;
    }

    private function write(\GdImage $image, string $path, string $extension): void
    {
        if ($extension === 'png' || $extension === 'webp') {
            imagealphablending($image, false);
            imagesavealpha($image, true);
        }
        $written = match ($extension) {
            'jpg' => imagejpeg($image, $path, $this->config->jpegQuality),
            'png' => imagepng($image, $path, 6),
            'gif' => imagegif($image, $path),
            'webp' => imagewebp($image, $path, $this->config->webpQuality),
            default => false,
        };
        if ($written !== true) {
            throw new \RuntimeException('GD could not write the image.');
        }
    }

    private function memoryAllows(int $pixels): bool
    {
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit <= 0) {
            return true;
        }

        return memory_get_usage(true) + $pixels * self::BYTES_PER_PIXEL < $limit;
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $number = (int) $value;

        return match (strtolower(substr($value, -1))) {
            'g' => $number * 1024 ** 3,
            'm' => $number * 1024 ** 2,
            'k' => $number * 1024,
            default => $number,
        };
    }
}
