<?php

declare(strict_types=1);

namespace Cms\Health\WebRoot;

/**
 * Whether the project's private folders can be reached from the web
 * (SECURITY.md §2).
 *
 * @internal
 */
enum Exposure: string
{
    /** The site and code roots are outside the document root. */
    case Outside = 'outside';
    /** The document root is not known. */
    case Unknown = 'unknown';
    /** Inside the document root, and the HTTP probe could not run. */
    case Inside = 'inside';
    /** Inside the document root, but the probe file was refused (.htaccess). */
    case Blocked = 'blocked';
    /** Inside the document root, and the probe file was downloaded. */
    case Served = 'served';
}
