<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    // Cloudflare Turnstile (public-form anti-spam, §23/R20). Keys are env-only: the public
    // site key renders the widget; the secret verifies tokens server-side and MUST stay out
    // of git. When unset (e.g. local/dev), Turnstile verification is skipped and the form
    // still relies on the honeypot + rate-limit.
    'turnstile' => [
        'site_key' => env('TURNSTILE_SITE_KEY'),
        'secret_key' => env('TURNSTILE_SECRET_KEY'),
        'verify_url' => env('TURNSTILE_VERIFY_URL', 'https://challenges.cloudflare.com/turnstile/v0/siteverify'),
    ],

    // Cloudflare account API token for R2 BUCKET administration (e.g. object-lifecycle rules — the R2
    // S3 credentials only cover objects, not bucket config). Account-scoped, so it stays out of git and
    // is unset in most envs. The R2 account id is derived from the R2 endpoint, not stored here.
    'cloudflare' => [
        'api_token' => env('CLOUDFLARE_API_TOKEN'),
        // Optional: the account id for the Workers quota check; unset = taken from R2_ENDPOINT.
        'account_id' => env('CLOUDFLARE_ACCOUNT_ID'),
        // The edge cache in front of the public pages: the id of its zone (storefront.edge_cache.zone is
        // that zone's name) and a token allowed only "Zone → Cache Purge" on it (a separate token: the
        // one above is the account token for R2). Either unset → nothing is purged; pages age out after
        // storefront.edge_cache.s_maxage.
        'zone_id' => env('CLOUDFLARE_ZONE_ID'),
        'purge_token' => env('CLOUDFLARE_PURGE_TOKEN'),
        // Cloudflare's edge addresses (https://www.cloudflare.com/ips/, the same list as `trusted_proxies`
        // in docker/caddy/Caddyfile: change both together). On a customer's own domain the app sees the
        // TCP peer; when that peer is one of these, the customer proxies the domain through their own
        // Cloudflare and the visitor's address is unknown (Shared\Support\ClientAddress::isCloudflareEdge).
        'edge_ranges' => [
            '173.245.48.0/20',
            '103.21.244.0/22',
            '103.22.200.0/22',
            '103.31.4.0/22',
            '141.101.64.0/18',
            '108.162.192.0/18',
            '190.93.240.0/20',
            '188.114.96.0/20',
            '197.234.240.0/22',
            '198.41.128.0/17',
            '162.158.0.0/15',
            '104.16.0.0/13',
            '104.24.0.0/14',
            '172.64.0.0/13',
            '131.0.72.0/22',
            '2400:cb00::/32',
            '2606:4700::/32',
            '2803:f800::/32',
            '2405:b500::/32',
            '2405:8100::/32',
            '2a06:98c0::/29',
            '2c0f:f248::/32',
        ],
    ],

    // IndexNow: tells Bing, Yandex and others which public pages of a website on its own domain
    // changed (Storefront\IndexNow). On in production only, so a test or a local copy never announces a
    // page; INDEXNOW_ENABLED overrides. The protocol takes at most 10,000 addresses a call.
    'indexnow' => [
        'enabled' => (bool) env('INDEXNOW_ENABLED', env('APP_ENV', 'production') === 'production'),
        'urls_per_call' => 10000,
    ],

    // Meta's Graph API, for a website's leads sent to the Conversions API (Storefront Tracking\Leads).
    // A version works for about two years: developers.facebook.com/docs/graph-api/changelog/versions
    // (read 09/12/2026) gives v25.0 «available until» 29/07/2028. Fixed here, not in .env, so the
    // address stays the one in code; a test fails 90 days before the expiry.
    'meta' => [
        'graph_version' => 'v25.0',
        'graph_version_expires' => '2028-07-29',
    ],

];
