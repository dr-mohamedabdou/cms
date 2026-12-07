<?php

declare(strict_types=1);

namespace Cms\Media\Upload;

/**
 * One entry of the built-in upload allow-list (ADR-026). The stored extension
 * and MIME type come from here, never from the client.
 */
final readonly class FileType
{
    public const string IMAGE = 'image';
    public const string DOCUMENT = 'document';
    public const string AUDIO = 'audio';
    public const string VIDEO = 'video';

    public const array KINDS = [self::IMAGE, self::DOCUMENT, self::AUDIO, self::VIDEO];

    /**
     * @param string $extension canonical stored extension
     * @param self::IMAGE|self::DOCUMENT|self::AUDIO|self::VIDEO $kind
     * @param list<string> $sniffed MIME types finfo may report for a genuine file
     * @param \Closure(string): bool $signature checks the file's leading bytes (and any container markers)
     */
    public function __construct(
        public string $extension,
        public string $kind,
        public string $mime,
        public array $sniffed,
        public \Closure $signature,
        public bool $text = false,
    ) {}

    public function isImage(): bool
    {
        return $this->kind === self::IMAGE;
    }
}
