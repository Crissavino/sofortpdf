<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as Middleware;
use Illuminate\Http\Request;

class TrustProxies extends Middleware
{
    /**
     * The headers that should be used to detect proxies.
     *
     * Despite the name, HEADER_X_FORWARDED_AWS_ELB is just
     * X-Forwarded-For | X-Forwarded-Proto | X-Forwarded-Port (0b0011010) —
     * exactly the three headers Cloudflare sends, and the one bitmask the
     * framework's getTrustedHeaderNames() switch accepts for a multi-header
     * set. Any other combination falls through to its `default:` branch,
     * which silently re-adds X-Forwarded-Host.
     *
     * X-Forwarded-Host is deliberately NOT trusted: Cloudflare does not set
     * it, so a client-supplied one would be passed through to us, and
     * trusting it would let a visitor change $request->getHost() (and every
     * generated URL). TrustHosts is commented out in the Kernel, so nothing
     * else would catch that.
     *
     * @var int
     */
    protected $headers = Request::HEADER_X_FORWARDED_AWS_ELB;

    /**
     * The trusted proxies for this application.
     *
     * Cloudflare's published ranges (see config/proxies.php). Without them
     * $request->ip() is the Cloudflare edge, which breaks every IP-keyed
     * lookup — above all ResolveVad's Tier 1/2, which then hands a visitor
     * the VAD (and currency) of whoever shared that edge.
     *
     * @return array<int, string>|string|null
     */
    protected function proxies()
    {
        return config('proxies.trusted');
    }
}
