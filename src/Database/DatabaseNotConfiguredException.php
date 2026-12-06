<?php

declare(strict_types=1);

namespace Cms\Database;

final class DatabaseNotConfiguredException extends DatabaseException
{
    public function __construct()
    {
        parent::__construct('The database is not configured. Run the installer or create config/app.php (see config/app.example.php).');
    }
}
