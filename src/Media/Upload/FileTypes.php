<?php

declare(strict_types=1);

namespace Cms\Media\Upload;

/**
 * The built-in upload allow-list (ADR-026, SECURITY.md §6). Configuration can
 * only narrow it (`media.allowed_extensions`). Each type pairs the MIME types
 * finfo may report with a check of the file's own bytes, so a file passes
 * only when its name, its sniffed type and its content agree.
 */
final class FileTypes
{
    private const string ZIP = "PK\x03\x04";
    private const int SCAN_CHUNK = 1 << 20;

    private function __construct() {}

    /**
     * @return array<string, FileType> client extension (lower case) => type
     */
    public static function all(): array
    {
        $starts = static fn(string ...$prefixes): \Closure => static function (string $path) use ($prefixes): bool {
            $head = self::head($path, 64);
            foreach ($prefixes as $prefix) {
                if (str_starts_with($head, $prefix)) {
                    return true;
                }
            }

            return false;
        };
        $jpeg = new FileType('jpg', FileType::IMAGE, 'image/jpeg', ['image/jpeg', 'image/pjpeg'], $starts("\xFF\xD8\xFF"));
        $ooxml = self::ooxml(...);
        $odf = static fn(string $mime): \Closure => static fn(string $path): bool => substr(self::head($path, 38 + strlen($mime)), 0, 4) === self::ZIP
            && substr(self::head($path, 38 + strlen($mime)), 30) === 'mimetype' . $mime;
        $zipMimes = ['application/zip', 'application/octet-stream', 'application/x-zip-compressed'];

        return [
            'jpg' => $jpeg,
            'jpeg' => $jpeg,
            'png' => new FileType('png', FileType::IMAGE, 'image/png', ['image/png'], $starts("\x89PNG\r\n\x1A\n")),
            'gif' => new FileType('gif', FileType::IMAGE, 'image/gif', ['image/gif'], $starts('GIF87a', 'GIF89a')),
            'webp' => new FileType('webp', FileType::IMAGE, 'image/webp', ['image/webp'], static function (string $path): bool {
                $head = self::head($path, 16);

                return str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP';
            }),
            'pdf' => new FileType('pdf', FileType::DOCUMENT, 'application/pdf', ['application/pdf'], $starts('%PDF-')),
            'docx' => new FileType('docx', FileType::DOCUMENT, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', ...$zipMimes], $ooxml('word/')),
            'xlsx' => new FileType('xlsx', FileType::DOCUMENT, 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', ...$zipMimes], $ooxml('xl/')),
            'pptx' => new FileType('pptx', FileType::DOCUMENT, 'application/vnd.openxmlformats-officedocument.presentationml.presentation', ['application/vnd.openxmlformats-officedocument.presentationml.presentation', ...$zipMimes], $ooxml('ppt/')),
            'odt' => new FileType('odt', FileType::DOCUMENT, 'application/vnd.oasis.opendocument.text', ['application/vnd.oasis.opendocument.text', ...$zipMimes], $odf('application/vnd.oasis.opendocument.text')),
            'ods' => new FileType('ods', FileType::DOCUMENT, 'application/vnd.oasis.opendocument.spreadsheet', ['application/vnd.oasis.opendocument.spreadsheet', ...$zipMimes], $odf('application/vnd.oasis.opendocument.spreadsheet')),
            'odp' => new FileType('odp', FileType::DOCUMENT, 'application/vnd.oasis.opendocument.presentation', ['application/vnd.oasis.opendocument.presentation', ...$zipMimes], $odf('application/vnd.oasis.opendocument.presentation')),
            'txt' => new FileType('txt', FileType::DOCUMENT, 'text/plain', ['text/plain'], static fn(string $path): bool => true, true),
            'csv' => new FileType('csv', FileType::DOCUMENT, 'text/csv', ['text/plain', 'text/csv', 'application/csv'], static fn(string $path): bool => true, true),
            'mp3' => new FileType('mp3', FileType::AUDIO, 'audio/mpeg', ['audio/mpeg', 'audio/mp3', 'audio/x-mpeg'], $starts('ID3', "\xFF\xFB", "\xFF\xF3", "\xFF\xF2")),
            'mp4' => new FileType('mp4', FileType::VIDEO, 'video/mp4', ['video/mp4'], static fn(string $path): bool => substr(self::head($path, 12), 4, 4) === 'ftyp'),
        ];
    }

    /**
     * Office Open XML: a ZIP archive with a content-types part and the format's folder.
     *
     * @param non-empty-string $folder
     *
     * @return \Closure(string): bool
     */
    private static function ooxml(string $folder): \Closure
    {
        return static fn(string $path): bool => str_starts_with(self::head($path, 4), self::ZIP)
            && self::contains($path, ['[Content_Types].xml', $folder]);
    }

    public static function forExtension(string $extension): ?FileType
    {
        return self::all()[strtolower($extension)] ?? null;
    }

    /**
     * The first bytes of a file.
     */
    public static function head(string $path, int $length): string
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return '';
        }
        $bytes = fread($handle, max(1, $length));
        fclose($handle);

        return $bytes === false ? '' : $bytes;
    }

    /**
     * Whether a file contains every marker (read in overlapping chunks).
     *
     * @param list<non-empty-string> $markers
     */
    public static function contains(string $path, array $markers): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        if ($markers === []) {
            return true;
        }
        $found = array_fill_keys($markers, false);
        $overlap = max(array_map(strlen(...), $markers));
        $tail = '';
        while (!feof($handle)) {
            $chunk = fread($handle, self::SCAN_CHUNK);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $window = $tail . $chunk;
            foreach ($markers as $marker) {
                if (!$found[$marker] && str_contains($window, $marker)) {
                    $found[$marker] = true;
                }
            }
            if (!in_array(false, $found, true)) {
                break;
            }
            $tail = substr($window, -$overlap);
        }
        fclose($handle);

        return !in_array(false, $found, true);
    }
}
