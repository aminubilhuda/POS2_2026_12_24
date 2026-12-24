<?php

return [
    /*
     * When false (default), API only accepts requests from 127.0.0.1 / ::1.
     * Set POS_ALLOW_LAN=true to enable Multi-Kasir over private LAN subnets.
     */
    'allow_lan' => (bool) env('POS_ALLOW_LAN', false),

    /*
     * Allowed IPv4/IPv6 CIDR subnets when POS_ALLOW_LAN=true (defaults to private RFC1918 LAN + loopback).
     */
    'allowed_cidrs' => array_filter(array_map(
        'trim',
        explode(',', (string) env('POS_ALLOWED_CIDRS', '127.0.0.1/32,::1/128,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16'))
    )),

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
     * Max terminals allowed during 14-day demo trial.
     */
    'demo_max_terminals' => (int) env('POS_DEMO_MAX_TERMINALS', 3),

    /*
     * Default pagination size & max allowed per page (PRD: max 50 results per page).
     */
    'max_per_page' => 50,
];
