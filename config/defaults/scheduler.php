<?php

declare(strict_types=1);

return [
    // Run due tasks after a web response when cron has not run for five
    // minutes (for hosts without cron). A real cron job is still preferred:
    // see INSTALLATION.md.
    'pseudo_cron' => true,
    // Seconds a pseudo-cron run may take after a response.
    'pseudo_cron_budget' => 20,
];
