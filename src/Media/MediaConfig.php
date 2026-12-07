<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Foundation\Config\Config;
use Cms\Media\Upload\FileType;
use Cms\Media\Upload\FileTypes;

/**
 * Media settings from `config/media.php` (ADR-026), with safe bounds.
 *
 * @internal
 */
final readonly class MediaConfig
{
    public int $maxUploadBytes;
    public int $maxImagePixels;
    public int $jpegQuality;
    public int $webpQuality;

    /** @var array<string, FileType> allowed client extensions => type */
    public array $types;

    /** @var array<string, int> variant name => longest side, smallest first */
    public array $variants;

    public function __construct(Config $config)
    {
        $this->maxUploadBytes = max(1024, $config->int('media.max_upload_bytes', 20 * 1024 * 1024));
        $this->maxImagePixels = min(100_000_000, max(10_000, $config->int('media.max_image_pixels', 40_000_000)));
        $this->jpegQuality = min(100, max(30, $config->int('media.jpeg_quality', 85)));
        $this->webpQuality = min(100, max(30, $config->int('media.webp_quality', 82)));

        $types = [];
        $known = FileTypes::all();
        foreach ($config->array('media.allowed_extensions', array_keys($known)) as $extension) {
            $type = is_string($extension) ? ($known[strtolower($extension)] ?? null) : null;
            if ($type !== null) {
                $types[strtolower((string) $extension)] = $type;
            }
        }
        $this->types = $types;

        $variants = [];
        foreach ($config->array('media.variants', ['thumb' => 320, 'medium' => 800, 'large' => 1600]) as $name => $size) {
            if (is_string($name) && preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $name) === 1 && is_int($size) && $size >= 16 && $size <= 8000) {
                $variants[$name] = $size;
            }
        }
        asort($variants);
        $this->variants = $variants;
    }

    /**
     * @return list<string>
     */
    public function kinds(): array
    {
        return array_values(array_unique(array_map(static fn(FileType $t): string => $t->kind, $this->types)));
    }

    /** The `accept` attribute of the upload input. */
    public function accept(): string
    {
        return implode(',', array_map(static fn(string $e): string => '.' . $e, array_keys($this->types)));
    }
}
