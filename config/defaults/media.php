<?php

declare(strict_types=1);

/*
 * Media library (ADR-026). Override in config/media.php.
 */
return [
    // Largest accepted upload in bytes. PHP's upload_max_filesize and post_max_size must also allow it.
    'max_upload_bytes' => 20 * 1024 * 1024,
    // File extensions to accept: a subset of the built-in list in Cms\Media\Upload\FileTypes.
    // Formats outside that list (SVG, HTML, archives, executables) cannot be enabled here.
    'allowed_extensions' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'pdf', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp', 'txt', 'csv', 'mp3', 'mp4'],
    // Largest image accepted, in pixels (width × height), checked before decoding.
    'max_image_pixels' => 40_000_000,
    'jpeg_quality' => 85,
    'webp_quality' => 82,
    // Variant name => longest side in pixels. Variants are never larger than the original.
    'variants' => [
        'thumb' => 320,
        'medium' => 800,
        'large' => 1600,
    ],
];
