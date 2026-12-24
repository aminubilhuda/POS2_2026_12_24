<?php

return [
    /*
     * Restrict API requests to local loopback (127.0.0.1 / ::1) for desktop single-PC security.
     * Set POS_ALLOW_LAN=true when switching to multi-cashier LAN mode.
     */
    'allow_lan' => (bool) env('POS_ALLOW_LAN', false),

    /*
     * Ed25519 public key (base64-encoded 32-byte key).
     * Application only ever stores the public key; private key stays strictly on the vendor's license server.
     */
    'license_public_key' => env('POS_LICENSE_PUBLIC_KEY', ''),

    /*
     * Demo duration in days before requiring an activated license.
     */
    'demo_days' => (int) env('POS_DEMO_DAYS', 14),

    /*
     * Default pagination size & max allowed per page (PRD: max 50 results per page).
     */
    'max_per_page' => 50,
];
