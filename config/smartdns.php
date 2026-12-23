<?php

return [
    // One panel policy, distributed with each complete entitlement snapshot.
    'presence' => (bool) env('SPEEDBOX_SMARTDNS_PRESENCE', true),
    'renewal_workers' => (int) env('SPEEDBOX_SMARTDNS_RENEWAL_WORKERS', 4),
    'ordinary_lease_seconds' => env('SPEEDBOX_SMARTDNS_ORDINARY_LEASE_SECONDS', 3600),
    // Existing pinned services keep their stored upstream and transport.
    'allow_automatic' => env('SPEEDBOX_SMARTDNS_AUTOMATIC', false),
    'allow_proxy_pilot' => env('SPEEDBOX_SMARTDNS_PROXY_PILOT', false),
    'gaming' => [
        // Explicit test-service scope. An empty list keeps operational routing disabled.
        'services' => array_values(array_filter(explode(',', (string) env('SPEEDBOX_SMARTDNS_GAMING_SERVICES', '')))),
        'test_control' => env('SPEEDBOX_SMARTDNS_GAMING_TEST_CONTROL', false),
        'new_services' => env('SPEEDBOX_SMARTDNS_GAMING_NEW_SERVICES', false),
        'streams' => (int) env('SPEEDBOX_SMARTDNS_GAMING_STREAMS', 12),
        'per_subscription_streams' => (int) env('SPEEDBOX_SMARTDNS_GAMING_USER_STREAMS', 2),
        'daily_mib' => (int) env('SPEEDBOX_SMARTDNS_GAMING_DAILY_MIB', 1024),
        'per_subscription_daily_mib' => (int) env('SPEEDBOX_SMARTDNS_GAMING_USER_MIB', 64),
        'kib_per_second' => (int) env('SPEEDBOX_SMARTDNS_GAMING_KIB_PER_SECOND', 2048),
        'rules' => (int) env('SPEEDBOX_SMARTDNS_GAMING_RULES', 16),
    ],
    'resolver' => [
        'version' => 1,
        'catalog_revision' => '2026-12-10.1',
        // Ordered bootstrap policy. Provider transport timings alone cannot establish CDN reachability.
        'catalog' => [
            ['id' => 'cloudflare-1', 'provider' => 'cloudflare', 'address' => '1.1.1.1', 'ecs' => false],
            ['id' => 'cloudflare-2', 'provider' => 'cloudflare', 'address' => '1.0.0.1', 'ecs' => false],
            ['id' => 'quad9-10', 'provider' => 'quad9', 'address' => '149.112.112.10', 'ecs' => false],
            ['id' => 'google-1', 'provider' => 'google', 'address' => '8.8.8.8', 'ecs' => true],
            ['id' => 'google-2', 'provider' => 'google', 'address' => '8.8.4.4', 'ecs' => true],
            ['id' => 'quad9-12', 'provider' => 'quad9', 'address' => '149.112.112.12', 'ecs' => true],
        ],
        // Populate only with reviewed, time-limited measurements from the matching network.
        // Required keys: asn, suffix, type, resolver, route, ecs, attempts, successes, expires.
        'evidence' => [],
        'probe_name' => 'example.com.',
        'cache_entries' => 4096,
        'cache_bytes' => 8 * 1024 * 1024,
    ],
];
