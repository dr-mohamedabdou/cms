<?php

declare(strict_types=1);

namespace Cms\Platform\Identity;

enum CloneStatus: string
{
    /** Fingerprint matches the current base URL and database. */
    case Original = 'original';
    /**
     * The identity was copied to another URL or database (a staging copy, a
     * restore elsewhere, or a clone). Central management must treat it as a
     * different installation until it is re-identified (Release 3).
     */
    case PossibleClone = 'possible_clone';
}
