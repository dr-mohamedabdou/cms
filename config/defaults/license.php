<?php

declare(strict_types=1);

return [
    // Base64 Ed25519 public keys of the vendor allowed to sign config/license.json.
    // Release builds ship the vendor key here. Empty: every license file is rejected
    // and the site runs as the community edition (fully functional, ADR-016).
    'vendor_public_keys' => [],
];
