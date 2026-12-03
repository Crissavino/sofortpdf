<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted proxies
    |--------------------------------------------------------------------------
    |
    | Read by App\Http\Middleware\TrustProxies. Without this list
    | $request->ip() returns the Cloudflare edge IP instead of the visitor's
    | (Cloudflare has been in front of sofortpdf since ~2026-06-08).
    |
    | The default below is the published Cloudflare range list, so the fix
    | works without touching the server .env. TRUSTED_PROXIES (comma
    | separated) overrides it — an escape hatch for when Cloudflare publishes
    | a new range before we get to redeploy.
    |
    | Do NOT set TRUSTED_PROXIES='*': the origin answers on its public IP, so
    | trusting any proxy lets anyone forge their own IP (and, via the
    | unvalidated CF-IPCountry header, their country and currency).
    |
    */

    'trusted' => env('TRUSTED_PROXIES') !== null
        ? array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('TRUSTED_PROXIES'))
        )))
        : [
            // Cloudflare IPv4 — https://www.cloudflare.com/ips-v4
            // Fetched 2026-12-03. See CLAUDE.md "Refrescar los rangos de
            // Cloudflare" for how to re-check this list.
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

            // Cloudflare IPv6 — https://www.cloudflare.com/ips-v6
            // Fetched 2026-12-03.
            '2400:cb00::/32',
            '2606:4700::/32',
            '2803:f800::/32',
            '2405:b500::/32',
            '2405:8100::/32',
            '2a06:98c0::/29',
            '2c0f:f248::/32',
        ],

];
