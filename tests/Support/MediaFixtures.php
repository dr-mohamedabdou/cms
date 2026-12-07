<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

/**
 * Builds genuine and malicious upload files in memory for media tests.
 */
final class MediaFixtures
{
    private function __construct() {}

    public static function jpeg(int $width = 40, int $height = 30, string $exif = ''): string
    {
        $bytes = self::gd($width, $height, static function (\GdImage $image): void {
            ob_start();
            imagejpeg($image, null, 90);
        });
        if ($exif === '') {
            return $bytes;
        }
        // An APP1 (Exif) segment straight after the SOI marker, as cameras write it.
        $segment = "Exif\0\0" . $exif;

        return "\xFF\xD8" . "\xFF\xE1" . pack('n', strlen($segment) + 2) . $segment . substr($bytes, 2);
    }

    public static function png(int $width = 40, int $height = 30): string
    {
        return self::gd($width, $height, static function (\GdImage $image): void {
            ob_start();
            imagepng($image);
        });
    }

    public static function gif(int $width = 40, int $height = 30): string
    {
        return self::gd($width, $height, static function (\GdImage $image): void {
            ob_start();
            imagegif($image);
        });
    }

    public static function webp(int $width = 40, int $height = 30): string
    {
        return self::gd($width, $height, static function (\GdImage $image): void {
            ob_start();
            imagewebp($image);
        });
    }

    /** A PNG whose header claims the given size (the pixel data stays 1×1). */
    public static function pngClaiming(int $width, int $height): string
    {
        $png = self::png(1, 1);

        // IHDR data starts at byte 16: width and height, 4 bytes each, big-endian.
        return substr($png, 0, 16) . pack('NN', $width, $height) . substr($png, 24);
    }

    public static function pdf(): string
    {
        return "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Kids [] /Count 0 >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n";
    }

    /**
     * A ZIP archive with the given entries.
     *
     * @param array<string, string> $entries name => content
     */
    public static function zip(array $entries): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'cms-zip');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);

        return $bytes;
    }

    public static function docx(): string
    {
        return self::zip([
            '[Content_Types].xml' => '<?xml version="1.0" encoding="UTF-8"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>',
            '_rels/.rels' => '<?xml version="1.0" encoding="UTF-8"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>',
            'word/document.xml' => '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Hello</w:t></w:r></w:p></w:body></w:document>',
        ]);
    }

    /**
     * @param \Closure(\GdImage): void $encode starts output buffering and writes the image
     */
    private static function gd(int $width, int $height, \Closure $encode): string
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        if ($image === false) {
            throw new \RuntimeException('GD failed.');
        }
        imagefilledrectangle($image, 0, 0, $width, $height, (int) imagecolorallocate($image, 30, 120, 200));
        imagefilledrectangle($image, 0, 0, intdiv($width, 2), intdiv($height, 2), (int) imagecolorallocate($image, 240, 200, 40));
        $encode($image);

        return (string) ob_get_clean();
    }
}
