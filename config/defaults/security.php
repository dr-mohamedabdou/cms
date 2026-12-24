<?php

declare(strict_types=1);

return [
    'headers' => [
        'referrer_policy' => 'strict-origin-when-cross-origin',
        'permissions_policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
        // For responses that set no policy of their own, including the public
        // site. The admin sets a strict nonce-based policy (SECURITY_REVIEW.md SR-04).
        'content_security_policy' => "frame-ancestors 'self'; base-uri 'self'; object-src 'none'",
        // Enable only once HTTPS works for the whole domain.
        'hsts_max_age' => 0,
        'hsts_include_subdomains' => false,
    ],
    // This site's /.well-known/security.txt (RFC 9116): where to report a
    // vulnerability in this site. Nothing is published until a contact and an
    // expiry date are set; after the expiry date it disappears. Contacts are
    // mailto:, https:// or tel: addresses; the other entries are optional.
    'disclosure' => [
        'contact' => [],
        'expires' => '', // YYYY-MM-DD, at most a year ahead is advised
        'encryption' => '', // https:// address of a public PGP key
        'policy' => '',
        'acknowledgments' => '',
        'preferred_languages' => '', // for example "en, ar"
    ],
    'extensions' => [
        // disabled | filesystem_only | signed_only | any  (SECURITY.md §8.2)
        'install_mode' => 'filesystem_only',
        // Extension registries (ADR-044, docs/MARKETPLACE.md): name => the
        // index's https address (or absolute path on this server) and the
        // registry's base64 Ed25519 public key. None by default.
        'registries' => [],
    ],
    'updates' => [
        // Extra Ed25519 public keys (key id => base64) trusted to sign core
        // update packages, beside resources/security/release-keys.json.
        'trusted_keys' => [],
    ],
];
