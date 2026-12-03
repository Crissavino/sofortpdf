<?php

namespace App\Http\Middleware;

use App\Classes\GetIpInformation;
use App\Models\BoPaymentRoute;
use App\Models\Customer;
use App\Services\Payment\VadRouter;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\View;

/**
 * Resolves which VAD (and therefore which company) is responsible for the
 * current visitor. Stores the result in the session and shares the
 * matching company profile with all blade views as `$company`.
 *
 * Tier 1: previously routed IPs are reused (bo_payment_routes lookup).
 * Tier 2: returning customer with a prior payment recovers their VAD.
 * Tier 3: fresh visitor → country-segmented weighted routing via VadRouter.
 */
class ResolveVad
{
    private VadRouter $vadRouter;

    public function __construct(VadRouter $vadRouter)
    {
        $this->vadRouter = $vadRouter;
    }

    public function handle(Request $request, Closure $next)
    {
        // Skip API + admin routes — the router only matters for user-facing
        // pages where the company profile is rendered.
        if ($request->is('api/*') || $request->is('admin*')) {
            return $next($request);
        }

        $forceProvider = $request->query('provider');

        $storedVad    = session('vad.used_vad');
        $needsResolve = !$storedVad
            || $forceProvider
            || empty($storedVad['bo_vad_id'])
            || !$this->vadBelongsToThisWebsite($storedVad);

        if ($needsResolve) {
            $this->resolveVad($request, $forceProvider);
        }

        // Always resolve country — even if VAD was cached or found by IP
        // (Tiers 1/2 skip detectCountry, so country_code may be unset).
        if (!session('country_code')) {
            $this->detectCountry($request);
        }

        $this->shareCompanyData();
        $this->captureUtmParams($request);

        return $next($request);
    }

    private function resolveVad(Request $request, ?string $forceProvider): void
    {
        $ip = $request->ip();

        if ($forceProvider) {
            $vad = $this->vadRouter->selectForcedVad($forceProvider, $ip);
            $this->storeVadInSession($vad);
            return;
        }

        // Tier 1 + 2: returning visitor lookup
        $existing = $this->findExistingVadByIp($ip);
        if ($existing) {
            Log::info('ResolveVad: Found existing VAD by IP', [
                'ip'         => $ip,
                'company_id' => $existing['company_id'],
                'source'     => $existing['source'],
            ]);
            $this->storeVadInSession($existing);
            return;
        }

        // Tier 3: fresh visitor → country-routed
        $countryCode = $this->detectCountry($request);
        $vad         = $this->vadRouter->selectVad($countryCode, $ip);
        $this->storeVadInSession($vad);
    }

    /**
     * Look up an existing VAD assignment for this IP. Two tiers:
     *   1. Most recent bo_payment_routes row scoped to this website's
     *      bo_websites.
     *   2. Most recent payment of a customer matching this IP.
     */
    private function findExistingVadByIp(string $ip): ?array
    {
        $websiteId = config('services.bo.website_id');

        $boWebsiteIds = collect();
        if ($websiteId) {
            try {
                $boWebsiteIds = DB::table('bo_websites')
                    ->where('website_id', $websiteId)
                    ->pluck('id');
            } catch (\Throwable $e) {
                Log::debug('ResolveVad: bo_websites lookup failed', ['error' => $e->getMessage()]);
            }
        }

        // Tier 1
        try {
            $query = BoPaymentRoute::where('ip', $ip)
                ->whereNotNull('bo_vad_id')
                ->with('vad')
                ->latest('id');

            if ($boWebsiteIds->isNotEmpty()) {
                $query->whereIn('bo_website_id', $boWebsiteIds);
            }

            $paymentRoute = $query->first();

            if ($paymentRoute && $paymentRoute->vad) {
                $vad = $paymentRoute->vad;
                return [
                    'gateway'          => $vad->payment_gateway_name,
                    'vad_name'         => $vad->name,
                    'bo_vad_id'        => $vad->id,
                    'company_id'       => $vad->company_id,
                    'segment'          => $paymentRoute->segment,
                    'currency'         => $paymentRoute->currency,
                    'currency_id'      => null,
                    'payment_route_id' => $paymentRoute->id,
                    'vad_product_id'   => $paymentRoute->bo_vad_product_id,
                    'account_id'       => null,
                    'bo_website_id'    => $paymentRoute->bo_website_id,
                    'source'           => 'payment_route',
                ];
            }
        } catch (\Throwable $e) {
            Log::debug('ResolveVad: tier-1 lookup failed', ['error' => $e->getMessage()]);
        }

        // Tier 2
        try {
            $customerQuery = Customer::where('ip', $ip);

            if ($websiteId) {
                $customerQuery->where('website_id', $websiteId);
            }

            $customerQuery->whereHas('payments', function ($q) use ($boWebsiteIds) {
                $q->whereNotNull('bo_vad_id');
                if ($boWebsiteIds->isNotEmpty()) {
                    $q->whereIn('bo_website_id', $boWebsiteIds);
                }
            });

            $customer = $customerQuery->first();

            if ($customer) {
                $paymentQuery = $customer->payments()
                    ->whereNotNull('bo_vad_id')
                    ->with('vad')
                    ->latest('id');

                if ($boWebsiteIds->isNotEmpty()) {
                    $paymentQuery->whereIn('bo_website_id', $boWebsiteIds);
                }

                $payment = $paymentQuery->first();

                $vadRelation = $payment ? $payment->getRelation('vad') : null;
                if ($vadRelation) {
                    $vad = $vadRelation;
                    return [
                        'gateway'          => $vad->payment_gateway_name,
                        'vad_name'         => $vad->name,
                        'bo_vad_id'        => $vad->id,
                        'company_id'       => $vad->company_id,
                        'segment'          => null,
                        'currency'         => null,
                        'currency_id'      => null,
                        'payment_route_id' => null,
                        'vad_product_id'   => null,
                        'account_id'       => null,
                        'bo_website_id'    => $payment->bo_website_id,
                        'source'           => 'customer_payment',
                    ];
                }
            }
        } catch (\Throwable $e) {
            Log::debug('ResolveVad: tier-2 lookup failed', ['error' => $e->getMessage()]);
        }

        return null;
    }

    private function storeVadInSession(array $vad): void
    {
        session([
            'vad.used_vad'        => $vad,
            'bo_vad_id'           => $vad['bo_vad_id'] ?? null,
            'bo_payment_route_id' => $vad['payment_route_id'] ?? null,
            'vad.company_id'      => $vad['company_id'] ?? null,
            'vad.currency'        => $vad['currency'] ?? null,
            'vad.currency_id'     => $vad['currency_id'] ?? null,
            'vad.segment'         => $vad['segment'] ?? null,
        ]);
    }

    private function detectCountry(Request $request): string
    {
        if ($code = session('country_code')) {
            return $code;
        }

        $ip = $request->ip();

        // Use filter_var to detect RFC1918 (10/8, 172.16/12, 192.168/16),
        // loopback (127/8 + ::1) and reserved ranges. The previous
        // `strpos($ip, '172.') === 0` matched the entire 172.0.0.0/8 block,
        // which falsely flags Cloudflare edges (172.64.0.0/13) as private.
        // That fix is now load-bearing: Cloudflare went in front of
        // sofortpdf around 2026-06-08, so this check sees CF edge IPs on
        // most requests. filter_var passes them (172.64/13 is public;
        // only 172.16/12 is private), so the geo lookup still runs.
        //
        // Note $ip here is the CF edge, not the visitor — TrustProxies
        // has no $proxies configured. It doesn't break country detection
        // because GetIpInformation reads HTTP_CF_IPCOUNTRY /
        // HTTP_CF_CONNECTING_IP from $_SERVER directly. It DOES affect
        // the IP-keyed lookups in findExistingVadByIp(). See pitfall 4
        // in CLAUDE.md.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            session(['country_code' => 'DE']);
            return 'DE';
        }

        try {
            $countryCode = GetIpInformation::get($ip, 'countryCode');

            if ($countryCode && strlen($countryCode) === 2) {
                $code = strtoupper($countryCode);
                session(['country_code' => $code]);
                return $code;
            }
        } catch (\Throwable $e) {
            Log::debug('ResolveVad: GetIpInformation failed', ['error' => $e->getMessage()]);
        }

        // Last resort: derive from locale
        $locale   = app()->getLocale();
        $fallback = $locale === 'en' ? 'GB' : 'DE';
        session(['country_code' => $fallback]);

        return $fallback;
    }

    /**
     * Guards the session against stale data from another brand sharing the
     * same IP (e.g., dev jumping between conversie-pdf and sofortpdf).
     */
    private function vadBelongsToThisWebsite(array $storedVad): bool
    {
        $websiteId = config('services.bo.website_id');

        if (!$websiteId) {
            return true;
        }

        $boWebsiteId = $storedVad['bo_website_id'] ?? null;

        if (!$boWebsiteId) {
            return false;
        }

        try {
            return DB::table('bo_websites')
                ->where('id', $boWebsiteId)
                ->where('website_id', $websiteId)
                ->exists();
        } catch (\Throwable $e) {
            Log::debug('ResolveVad: vadBelongsToThisWebsite check failed', ['error' => $e->getMessage()]);
            return true; // fail open
        }
    }

    private function shareCompanyData(): void
    {
        $defaultId = (int) config('company.default_company_id', 1);
        $companyId = (int) session('vad.company_id', $defaultId);

        $profile = config("company.profiles.{$companyId}")
            ?? config("company.profiles.{$defaultId}");

        View::share('company', $profile);
        View::share('companyEmail', config('company.email'));
        View::share('companyWebsite', config('company.website'));

        // Pricing — resolved once per session from bo_products via the VAD
        // route, cached so subsequent requests skip the DB queries.
        $pricing = session('vad.pricing');

        if (!$pricing) {
            try {
                $stripeService = app(\App\Services\Payment\StripeService::class);
                $data = $stripeService->resolvePaymentData();

                $currency = $data['currency'] ?: 'EUR';
                $pricing = [
                    'trial'           => $data['trial_price'] ?: 0.69,
                    'trial_marketing' => $this->trialMarketingPrice($currency),
                    'subscription'    => $data['subscription_price'] ?: 39.90,
                    'currency'        => $currency,
                    'symbol'          => $this->currencySymbol($currency),
                ];
                session(['vad.pricing' => $pricing]);
            } catch (\Throwable $e) {
                Log::debug('ResolveVad: pricing resolution failed', ['error' => $e->getMessage()]);
                $pricing = [
                    'trial'           => 0.69,
                    'trial_marketing' => (float) env('TRIAL_MARKETING_PRICE', 2.00),
                    'subscription'    => 39.90,
                    'currency'        => 'EUR',
                    'symbol'          => '€',
                ];
            }
        }

        View::share('pricing', $pricing);
    }

    /**
     * Capture UTM parameters on first visit and persist in session.
     * Only overwrites if new UTM params are present (preserves original attribution).
     */
    private function captureUtmParams(Request $request): void
    {
        $utmKeys = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term'];
        $hasNew  = false;
        $params  = [];

        foreach ($utmKeys as $key) {
            $val = $request->query($key);
            if ($val !== null && $val !== '') {
                $params[$key] = $val;
                $hasNew = true;
            }
        }

        // Click identifiers also indicate paid traffic. URLs with only
        // gclid/fbclid (no utm_* — happens with hand-tagged links,
        // referrer-policy trimming, or some non-Google ad networks)
        // would otherwise fall through to the referer check and miss.
        $gclid       = $request->query('gclid');
        $fbclid      = $request->query('fbclid');
        $hasClickId  = !empty($gclid) || !empty($fbclid);

        if ($hasNew || $hasClickId) {
            session(['cameFromAds' => true]);

            if ($hasNew) {
                session(['utm_params' => $params]);
            }
            if ($gclid) {
                session(['gclid' => $gclid]);
                $params['gclid'] = $gclid;
                session(['utm_params' => $params]);
            }
            if ($fbclid) {
                session(['fbclid' => $fbclid]);
            }
        }

        // Last-resort fallback: referer matches a known ads network.
        // Modern referrer-policy strips most of these, kept for the
        // rare cases where the URL was clean but the referer leaked.
        // Also rescues utm_params from the referer's query string when
        // the customer landed on an ad URL and then immediately POSTed
        // to a clean API endpoint (without this, cameFromAds=true but
        // utm_campaign would stay empty in GoogleAdsDetail).
        $referer = $request->headers->get('referer', '');
        if ($referer && preg_match('/[?&]gclid=/i', $referer)) {
            session(['cameFromAds' => true]);

            if (!session('utm_params')) {
                $refQuery = parse_url($referer, PHP_URL_QUERY);
                if ($refQuery) {
                    parse_str($refQuery, $refParams);
                    $captured = [];
                    foreach (['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'gclid'] as $key) {
                        if (isset($refParams[$key]) && $refParams[$key] !== '') {
                            $captured[$key] = $refParams[$key];
                        }
                    }
                    if (!empty($captured)) {
                        session(['utm_params' => $captured]);
                        if (isset($captured['gclid'])) {
                            session(['gclid' => $captured['gclid']]);
                        }
                    }
                }
            }
        }
    }

    /**
     * Precio tachado del trial, por moneda.
     *
     * `TRIAL_MARKETING_PRICE` es un único valor en EUR (2.00). Con un VAD que
     * cobra en otra moneda ese número no significa nada: contra un trial de
     * 290 Ft un tachado de "2 Ft" es absurdo y además deja $hasTrialDiscount
     * en false por comparar magnitudes de distinta moneda.
     *
     * Por moneda distinta de EUR se lee `TRIAL_MARKETING_PRICE_<ISO>` (p.ej.
     * `TRIAL_MARKETING_PRICE_HUF`). Si no está cargada devuelve 0, que es el
     * caso "sin tachado": el modal muestra sólo el precio real. EUR sigue
     * leyendo `TRIAL_MARKETING_PRICE` con el mismo default de siempre.
     */
    private function trialMarketingPrice(string $currency): float
    {
        $currency = strtoupper($currency);

        if ($currency === 'EUR') {
            return (float) env('TRIAL_MARKETING_PRICE', 2.00);
        }

        return (float) env('TRIAL_MARKETING_PRICE_' . $currency, 0);
    }

    private function currencySymbol(string $currency): string
    {
        $map = [
            'EUR' => '€', 'USD' => '$', 'GBP' => '£', 'RON' => 'lei',
            'CHF' => 'CHF', 'HUF' => 'Ft', 'CZK' => 'Kč', 'PLN' => 'zł',
        ];
        return $map[strtoupper($currency)] ?? $currency;
    }
}
