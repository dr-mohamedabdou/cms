<?php

declare(strict_types=1);

return [
    // auto: after applying an update, run "bin/cms update:finish" in a new
    // PHP process when one can be started; request: always finish it in the
    // next admin request (or from the console).
    'finish' => 'auto',
    // The PHP command-line binary for that process, when it is not found.
    'php_binary' => null,
];
