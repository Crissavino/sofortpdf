<?php

namespace Tests\Feature;

use App\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Cloudflare sits in front of sofortpdf. Until 2026-12-03 TrustProxies had
 * no $proxies, so $request->ip() was the Cloudflare edge IP and every
 * IP-keyed lookup (above all ResolveVad's Tier 1) collided across unrelated
 * visitors.
 *
 * Request::setTrustedProxies() is static global state, so every test here
 * restores it in tearDown().
 */
class TrustProxiesCloudflareTest extends TestCase
{
    /** A real Cloudflare edge address (inside 162.158.0.0/15). */
    private const CF_EDGE = '162.158.78.21';

    /** A Cloudflare IPv6 edge (inside 2606:4700::/32). */
    private const CF_EDGE_V6 = '2606:4700:3033::6815:1b2c';

    private const VISITOR = '81.182.40.7';

    protected function tearDown(): void
    {
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);

        parent::tearDown();
    }

    /** Run the global TrustProxies middleware over a built request. */
    private function pipe(array $server, array $headers = []): Request
    {
        $request = Request::create('https://sofortpdf.com/hu/pdf-to-word', 'GET', [], [], [], $server);

        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }

        (new TrustProxies())->handle($request, fn ($r) => $r);

        return $request;
    }

    public function test_cloudflare_ranges_are_trusted_by_default(): void
    {
        $proxies = config('proxies.trusted');

        $this->assertIsArray($proxies);
        $this->assertNotEmpty($proxies);
        $this->assertNotContains('*', $proxies, 'The origin is publicly reachable — never trust every proxy.');
        $this->assertContains('162.158.0.0/15', $proxies);
        $this->assertContains('2606:4700::/32', $proxies);
    }

    public function test_request_ip_is_the_visitor_behind_a_cloudflare_edge(): void
    {
        $request = $this->pipe(
            ['REMOTE_ADDR' => self::CF_EDGE],
            ['X-Forwarded-For' => self::VISITOR]
        );

        $this->assertSame(self::VISITOR, $request->ip());
    }

    public function test_request_ip_is_the_visitor_behind_an_ipv6_cloudflare_edge(): void
    {
        $request = $this->pipe(
            ['REMOTE_ADDR' => self::CF_EDGE_V6],
            ['X-Forwarded-For' => self::VISITOR]
        );

        $this->assertSame(self::VISITOR, $request->ip());
    }

    /**
     * Cloudflare appends to any X-Forwarded-For the client already sent, so
     * the forged entry lands to the LEFT of the real one. Symfony keeps the
     * right-most untrusted hop, so the forgery must not win.
     */
    public function test_a_forged_x_forwarded_for_entry_cannot_displace_the_visitor(): void
    {
        $request = $this->pipe(
            ['REMOTE_ADDR' => self::CF_EDGE],
            ['X-Forwarded-For' => '1.2.3.4, ' . self::VISITOR]
        );

        $this->assertSame(self::VISITOR, $request->ip());
    }

    /**
     * Hitting the origin directly, bypassing Cloudflare: REMOTE_ADDR is not
     * in a trusted range, so X-Forwarded-For must be ignored entirely.
     */
    public function test_a_direct_request_to_the_origin_cannot_spoof_its_ip(): void
    {
        $attacker = '203.0.113.9';

        $request = $this->pipe(
            ['REMOTE_ADDR' => $attacker],
            ['X-Forwarded-For' => '81.182.40.7']
        );

        $this->assertSame($attacker, $request->ip());
    }

    /**
     * X-Forwarded-Host is not in the trusted header set: Cloudflare does not
     * send it, so a client-supplied one reaches us untouched and must not be
     * able to move $request->getHost().
     */
    public function test_x_forwarded_host_is_not_trusted(): void
    {
        $request = $this->pipe(
            ['REMOTE_ADDR' => self::CF_EDGE],
            [
                'X-Forwarded-For'  => self::VISITOR,
                'X-Forwarded-Host' => 'evil.example.com',
            ]
        );

        $this->assertSame('sofortpdf.com', $request->getHost());
    }

    /** X-Forwarded-Proto from Cloudflare IS trusted — https detection. */
    public function test_x_forwarded_proto_is_trusted(): void
    {
        $request = Request::create('http://sofortpdf.com/hu/pdf-to-word', 'GET', [], [], [], [
            'REMOTE_ADDR' => self::CF_EDGE,
        ]);
        $request->headers->set('X-Forwarded-For', self::VISITOR);
        $request->headers->set('X-Forwarded-Proto', 'https');

        (new TrustProxies())->handle($request, fn ($r) => $r);

        $this->assertTrue($request->isSecure());
    }

    /**
     * The list is read from config (which is what TRUSTED_PROXIES in the
     * server .env overrides), not hardcoded in the middleware.
     */
    public function test_trusted_proxies_come_from_config(): void
    {
        config(['proxies.trusted' => ['10.9.8.7']]);

        $request = $this->pipe(
            ['REMOTE_ADDR' => '10.9.8.7'],
            ['X-Forwarded-For' => self::VISITOR]
        );

        $this->assertSame(self::VISITOR, $request->ip());

        $stillEdge = $this->pipe(
            ['REMOTE_ADDR' => self::CF_EDGE],
            ['X-Forwarded-For' => self::VISITOR]
        );

        $this->assertSame(self::CF_EDGE, $stillEdge->ip());
    }
}
