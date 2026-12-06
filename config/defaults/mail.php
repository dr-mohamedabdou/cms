<?php

declare(strict_types=1);

return [
    // smtp://user:pass@smtp.example.com:587, native://default (PHP mail()),
    // null://null (discard), log://default (development only: writes to the log).
    'dsn' => 'native://default',
    // Defaults to no-reply@{host of app.url}.
    'from_address' => '',
    'from_name' => '',
];
