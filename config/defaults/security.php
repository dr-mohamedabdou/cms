<?php

declare(strict_types=1);

return [
    'headers' => [
        'referrer_policy' => 'strict-origin-when-cross-origin',
        'permissions_policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        // Conservative default until the nonce-based admin CSP lands (Phase 5).
        'content_security_policy' => "frame-ancestors 'self'; base-uri 'self'; object-src 'none'",
        // Enable only once HTTPS works for the whole domain.
        'hsts_max_age' => 0,
        'hsts_include_subdomains' => false,
    ],
    'extensions' => [
        // disabled | filesystem_only | signed_only | any  (SECURITY.md §8.2)
        'install_mode' => 'filesystem_only',
    ],
    'updates' => [
        // Extra Ed25519 public keys (key id => base64) trusted to sign core
        // update packages, beside resources/security/release-keys.json.
        'trusted_keys' => [],
    ],
];
