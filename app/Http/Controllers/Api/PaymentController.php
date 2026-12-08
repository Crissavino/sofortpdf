<?php

namespace App\Http\Controllers\Api;

use App\Classes\GetIpInformation;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Payment;
use App\Services\Payment\PaymentGatewayFactory;
use App\Services\Payment\StripeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Payment API — 3-step flow delegated to BO (same as contract-kit):
 *   1. POST /api/payment/create-customer
 *   2. POST /api/payment/pay-trial
 *   3. POST /api/payment/create-subscription
 *
 * Sofortpdf never talks to Stripe directly; the BO handles everything.
 */
class PaymentController extends Controller
{
    private PaymentGatewayFactory $gatewayFactory;
    private StripeService $stripeService;

    public function __construct(PaymentGatewayFactory $gatewayFactory, StripeService $stripeService)
    {
        $this->gatewayFactory = $gatewayFactory;
        $this->stripeService  = $stripeService;
    }

    /**
     * Step 1: Create/find customer locally + forward to BO to create
     * the Stripe customer. Returns customer_id for the next steps.
     */
    /**
     * Resolve locale from session/referer for API routes (they don't pass
     * through the locale middleware).
     */
    private function setLocale(Request $request): void
    {
        $supported = config('locales.supported', ['en']);
        $default   = config('locales.default', 'en');
        $locale    = session('locale', $default);

        if (!$locale || !in_array($locale, $supported, true)) {
            // Fall back to whichever supported locale appears first in
            // the referer path (e.g. https://…/hu/merge-pdf → 'hu').
            $referer = $request->headers->get('referer', '');
            $locale  = $default;
            foreach ($supported as $candidate) {
                if (str_contains($referer, "/{$candidate}/")) {
                    $locale = $candidate;
                    break;
                }
            }
        }
        app()->setLocale($locale);
    }

    /**
     * Login URL for the locale resolved by setLocale(), mirroring the
     * 'login' fallback route in routes/web.php.
     */
    private function localizedLoginUrl(): string
    {
        $locale = app()->getLocale();
        $slug   = config("locales.auth_slugs.{$locale}.login", 'login');

        return url("/{$locale}/{$slug}");
    }

    public function createCustomer(Request $request): JsonResponse
    {
        $this->setLocale($request);

        $validated = $request->validate([
            'email'             => 'required|email',
            'full_name'         => 'required|string|max:255',
            'payment_method_id' => 'required|string',
        ]);

        $parts     = explode(' ', trim($validated['full_name']), 2);
        $firstName = $parts[0];
        $lastName  = $parts[1] ?? '';
        $email     = strtolower(trim($validated['email']));
        $websiteId = (int) config('services.bo.website_id');

        // Pre-flight 1: this session already owns an active entitlement, so
        // there is nothing to sell — whatever email was typed. A stale tool
        // page (public, cacheable, so the baked paywall flag survives the
        // payment) asked for money the server knows is not due. Answer
        // "already entitled" and let the modal resume the conversion it
        // interrupted, instead of opening a second account for the same
        // person.
        //
        // This is the guard that was missing on 2026-10-07: customer 72329
        // paid a trial at 09:49, was shown the modal again at 09:51 by a
        // cached page, and — because the per-email check below cannot fire
        // for an address we have never seen — went on to open three more
        // accounts with three more €0.69 trials, each with its own €39.90
        // subscription. Keyed on the session, not the email, precisely
        // because she used a different email every time.
        $current = $request->user();
        if ($current && $current->hasSofortpdfSubscription()) {
            Log::warning('PaymentController::createCustomer — session already entitled, nothing to charge', [
                'customer_id'  => $current->id,
                'typed_email'  => $email,
                'same_account' => $current->email === $email,
                'ip'           => $request->ip(),
            ]);
            Log::channel('activity')->info('payment_step1_already_entitled', [
                'customer_id' => $current->id,
                'typed_email' => $email,
                'ip'          => $request->ip(),
            ]);

            return response()->json([
                'success'          => true,
                'already_entitled' => true,
                'customer_id'      => $current->id,
            ]);
        }

        // Pre-flight 2: not this session, but the typed email belongs to an
        // account that is already subscribed. Genuine stop — we must not
        // charge a second time (the Lenka case) — but it has to be an exit,
        // not a dead end: ship a login URL so the modal can offer the only
        // action that actually helps. Without it the user's only way forward
        // is inventing a new address, which is how we sell a duplicate.
        $existing = Customer::where('email', $email)
            ->where('website_id', $websiteId)
            ->first();
        if ($existing && $existing->hasSofortpdfSubscription()) {
            Log::warning('PaymentController::createCustomer — email already has active subscription', [
                'customer_id' => $existing->id,
                'email'       => $email,
                'ip'          => $request->ip(),
            ]);
            return response()->json([
                'success'   => false,
                'message'   => __('payment.err_already_subscribed'),
                'error'     => [
                    'type' => 'already_subscribed',
                    'code' => 'already_subscribed',
                ],
                'login_url' => $this->localizedLoginUrl(),
            ], 409);
        }

        // Create/find customer in shared DB (scoped to this brand)
        $plainPassword = Str::random(16);

        $customer = Customer::updateOrCreate(
            ['email' => $email, 'website_id' => $websiteId],
            [
                'first_name'          => $firstName,
                'last_name'           => $lastName,
                'ip'                  => $request->ip(),
                'country'             => GetIpInformation::get($request->ip(), 'countryCode')
                    ?? strtolower(session('country_code', 'de')),
                'language'            => app()->getLocale(),
                'last_time_connected' => now(),
                'came_from_ads'       => session('cameFromAds') ? 1 : 0,
            ]
        );

        $isNewCustomer = empty($customer->password);
        if ($isNewCustomer) {
            $customer->update(['password' => Hash::make($plainPassword)]);
        }

        // Preserve VAD session data across the login (Auth::login regenerates
        // the session, which would wipe the vad.* keys set by ResolveVad).
        $vadData = [
            'vad.used_vad'        => session('vad.used_vad'),
            'vad.company_id'      => session('vad.company_id'),
            'vad.currency'        => session('vad.currency'),
            'vad.currency_id'     => session('vad.currency_id'),
            'vad.segment'         => session('vad.segment'),
            'vad.pricing'         => session('vad.pricing'),
            'bo_vad_id'           => session('bo_vad_id'),
            'bo_payment_route_id' => session('bo_payment_route_id'),
            'country_code'        => session('country_code'),
        ];

        Auth::login($customer);

        // Restore VAD + set customer id
        foreach ($vadData as $key => $value) {
            if ($value !== null) {
                session([$key => $value]);
            }
        }
        session(['idCustomer' => $customer->id]);

        // Forward to BO to create Stripe customer
        $gateway = $this->gatewayFactory->resolveFromSession();
        $result  = $gateway->createCustomer([
            'customer_id'       => $customer->id,
            'email'             => $email,
            'first_name'        => $firstName,
            'last_name'         => $lastName,
            'payment_method_id' => $validated['payment_method_id'],
            'ip'                => $request->ip(),
            'website_id'        => $websiteId,
            'bo_payment_route_id' => session('bo_payment_route_id'),
        ]);

        if (!($result['success'] ?? false)) {
            Log::error('PaymentController::createCustomer BO failed');
            return response()->json(['success' => false, 'message' => __('payment.err_generic')], 422);
        }

        // Store Stripe customer ID from BO response
        $stripeCustomerId = $result['customer']['bo_stripe_customer']['id_stripe_customer'] ?? null;
        session(['stripe_customer_id' => $stripeCustomerId]);

        // Save Google Ads details (same as conversie-pdf / contract-kit)
        $this->saveGoogleAdsDetails(session('utm_params', []), $customer->id);

        Log::channel('activity')->info('payment_step1_customer_created', [
            'customer_id' => $customer->id,
            'email'       => $email,
            'ip'          => $request->ip(),
            'from_ads'    => session('cameFromAds') ? true : false,
        ]);

        return response()->json([
            'success'     => true,
            'customer_id' => $customer->id,
            'csrf_token'  => csrf_token(),
        ]);
    }

    /**
     * Step 2: Pay trial — forward to BO, which charges via Stripe.
     * Returns paymentIntent for 3DS handling on the frontend.
     */
    public function payTrial(Request $request): JsonResponse
    {
        $this->setLocale($request);

        $validated = $request->validate([
            'payment_method_id' => 'required|string',
        ]);

        $customerId = session('idCustomer');

        // Idempotency guard — bail out if this customer already paid the
        // trial successfully within the last 30 minutes. Without this the
        // BO charges Stripe again on every call: lenka.imex@gmail.com on
        // 2026-05-15 hit /api/payment/pay-trial three times in 4 minutes
        // (08:17, 08:19, 08:21) and ended up with 3 Stripe charges + 3
        // subscriptions. The 3-step flow has no native idempotency upstream.
        if ($customerId) {
            $recent = Payment::where('customer_id', $customerId)
                ->where('payment_status_id', 2)
                ->where('create_time', '>=', now()->subMinutes(30))
                ->latest('id')
                ->first();

            if ($recent) {
                Log::warning('PaymentController::payTrial — duplicate detected, returning cached success', [
                    'customer_id'  => $customerId,
                    'payment_id'   => $recent->id,
                    'age_seconds'  => now()->diffInSeconds($recent->create_time),
                    'ip'           => $request->ip(),
                ]);
                session(['payment_id' => $recent->id]);
                return response()->json([
                    'success'       => true,
                    'paymentIntent' => null,
                    'duplicate'     => true,
                ]);
            }
        }

        $gateway = $this->gatewayFactory->resolveFromSession();

        $result = $gateway->payTrial([
            'stripe_customer_id' => session('stripe_customer_id'),
            'payment_method_id'  => $validated['payment_method_id'],
        ]);

        Log::info('PaymentController::payTrial BO response', ['result' => $result]);

        if (!($result['success'] ?? false)) {
            $this->savePaymentFailed($customerId, $result['message'] ?? 'Payment failed');
        } else {
            $paymentId = $this->savePaymentSuccess($customerId);
            session(['payment_id' => $paymentId]);
        }

        return response()->json($result);
    }

    /**
     * Step 3: Create subscription — called AFTER trial + 3DS succeeds.
     * Forward to BO, update payment status locally, return confirmation URL.
     */
    public function createSubscription(Request $request): JsonResponse
    {
        $this->setLocale($request);

        $validated = $request->validate([
            'payment_method_id' => 'required|string',
        ]);

        $customerId = session('idCustomer');

        // Idempotency guard — same problem as payTrial: the BO creates a
        // brand-new Stripe subscription on every call, regardless of
        // whether the same customer already has one for this product.
        // last_four_digit is populated only after step 3 succeeds, so its
        // presence on a recent payment means "subscription was created
        // for this trial already, do not call the BO again."
        if ($customerId) {
            $recent = Payment::where('customer_id', $customerId)
                ->where('payment_status_id', 2)
                ->where('create_time', '>=', now()->subMinutes(30))
                ->whereNotNull('last_four_digit')
                ->latest('id')
                ->first();

            if ($recent) {
                Log::warning('PaymentController::createSubscription — duplicate detected, returning cached success', [
                    'customer_id' => $customerId,
                    'payment_id'  => $recent->id,
                    'ip'          => $request->ip(),
                ]);
                return response()->json([
                    'success'   => true,
                    'duplicate' => true,
                ]);
            }
        }

        $gateway = $this->gatewayFactory->resolveFromSession();

        $result = $gateway->createSubscription([
            'stripe_customer_id' => session('stripe_customer_id'),
            'payment_method_id'  => $validated['payment_method_id'],
        ]);

        Log::info('PaymentController::createSubscription BO response', ['result' => $result]);

        if (!($result['success'] ?? false)) {
            return response()->json(['success' => false, 'message' => __('payment.err_generic')], 422);
        }

        // Update payment with card details (like contract-kit)
        $payment    = Payment::where('customer_id', $customerId)->latest('id')->first();

        if ($payment) {
            $paymentMethod = $result['paymentMethod'] ?? null;
            if ($paymentMethod) {
                $card        = $paymentMethod['card'] ?? [];
                $billingName = $paymentMethod['billing_details']['name'] ?? null;

                $payment->last_four_digit  = $card['last4'] ?? null;
                $payment->cardholders_name = $billingName;
                $payment->hash_card        = hash('sha1', str_repeat('0', 12) . ($card['last4'] ?? '0000'));
            }

            $payment->payment_status_id = 2; // subscribed
            $payment->payment_code      = (string) $payment->id;
            $payment->processed         = now();
            $payment->save();
        }

        // Create/update subscription row so hasSofortpdfSubscription() returns
        // true on subsequent requests (the paywall middleware checks this).
        $vad       = $this->getVadSessionData();
        $websiteId = (int) config('services.bo.website_id');

        try {
            \App\Models\Subscription::updateOrCreate(
                ['customer_id' => $customerId, 'website_id' => $websiteId],
                [
                    'bo_website_id'          => $vad['bo_website_id'],
                    'company_id'             => (int) session('vad.company_id', config('company.default_company_id', 1)),
                    'bo_product_id'          => $payment->bo_product_id ?? 0,
                    'payment_provider_id'    => 1, // Stripe
                    'plan_type'              => 'monthly',
                    'is_trial_active'        => true,
                    'trial_started_at'       => now(),
                    'trial_ends_at'          => now()->addDays((int) config('services.stripe.trial_days', 2)),
                    'is_subscription_active' => false,
                    'subscription_started_at'=> null,
                ]
            );
        } catch (\Throwable $e) {
            Log::warning('Subscription upsert failed', ['error' => $e->getMessage()]);
        }

        Log::channel('activity')->info('payment_success', [
            'customer_id' => $customerId,
            'amount'      => session('vad.pricing.trial', 0.69),
            'currency'    => session('vad.pricing.currency', 'EUR'),
        ]);

        // EL NUMERADOR DEL EMBUDO. Hasta hoy `funnel_events` tenia los
        // intentos y CERO de las conversiones que salieron de ellos: los
        // cuatro eventos vivos los emite un `fetch` del front, y el exito del
        // cobro no lo sabe el navegador -- lo sabe este metodo, despues de que
        // el BO contesto. Por eso es codigo de servidor y no una linea de
        // blade.
        //
        // Van los DOS eventos y no uno: el cobro del trial (`payment_succeeded`)
        // y el comienzo del trial (`trial_started`), que es el upsert de arriba
        // con `is_trial_active`. Son dos momentos distintos de la taxonomia y
        // los dos pueden llevar `customer_id` (`EventRow::EVENTOS_CON_CLIENTE`).
        //
        // Va DESPUES de la guardia de duplicados (arriba, que retorna antes):
        // un segundo POST del mismo trial no suma una conversion.
        $this->emitirEventoDeEmbudo($request, 'payment_succeeded', $customerId);
        $this->emitirEventoDeEmbudo($request, 'trial_started', $customerId);

        // Send emails after payment (same as conversie-pdf: registration + order)
        $customer = \App\Models\Customer::find($customerId);
        if ($customer) {
            $emailService = app(\App\Services\EmailService::class);
            $locale = app()->getLocale();
            $trialPrice = session('vad.pricing.trial', 0.69);
            $symbol = session('vad.pricing.symbol', '€');
            $amount = number_format($trialPrice, 2, ',', '') . ' ' . $symbol;
            $orderNumber = $payment ? $payment->order_number : '';

            // What the customer is actually signing up for. Read from the same
            // resolved VAD pricing the modal quotes, never from a constant, so
            // the email cannot drift away from what gets charged.
            $monthlyPrice  = session('vad.pricing.subscription');
            $monthlyAmount = $monthlyPrice
                ? number_format((float) $monthlyPrice, 2, ',', '') . ' ' . $symbol
                : '';
            $trialDays = (int) config('services.stripe.trial_days', 2);

            $emailService->sendWelcome($customer, '', $locale);
            $emailService->sendOrderConfirmation($customer, $amount, $orderNumber, $locale, $monthlyAmount, $trialDays);
        }

        return response()->json([
            'success' => true,
        ]);
    }

    /* ── Helpers ── */

    /**
     * Escribe una fila de `funnel_events` para un evento que solo el servidor
     * conoce. Es el espejo de la ruta `/api/log/event` (routes/web.php:207),
     * con tres diferencias que vienen de donde corre:
     *
     *  - LA SESION sale del atributo que deja `AttachFunnelSession`. Esta
     *    disponible porque `routes/web.php` usa el grupo `web`, que es donde
     *    el middleware esta registrado (`app/Http/Kernel.php:43`). Con el flag
     *    apagado el middleware no setea nada, pero tampoco llegamos: la guardia
     *    de `habilitado()` esta antes.
     *
     *  - LA ATRIBUCION sale de la SESION (`utm_params`, `gclid`, que escribe
     *    `ResolveVad`) y no del cuerpo del POST: el front de pago no manda
     *    utm, y creerle al cliente aca seria peor que no tenerlos.
     *
     *  - `device` QUEDA EN 'other'. El servidor no lo sabe en este punto y
     *    deducirlo del user-agent seria leer justo lo que el diseño decidio no
     *    guardar. Es una perdida conocida de la dimension `device` para los
     *    dos eventos de conversion, no un dato inventado.
     *
     * NUNCA PUEDE HACER FALLAR EL COBRO. `EventRecorder::record()` ya difiere
     * el INSERT a `terminating()` y captura, pero `EventRow::build()` corre
     * in-cycle y TIRA a proposito ante un evento fuera de la taxonomia. Por eso
     * el try/catch envuelve las dos cosas: a esta altura el cobro ya ocurrio y
     * ninguna linea de instrumentacion vale un 500 en la pagina de pago.
     */
    private function emitirEventoDeEmbudo(Request $request, string $evento, $customerId): void
    {
        if (!\App\Src\Funnel\EventRecorder::habilitado()) {
            return;
        }

        try {
            $sesion = (string) $request->attributes->get(
                \App\Http\Middleware\AttachFunnelSession::ATRIBUTO,
                ''
            );

            $utm = (array) session('utm_params', []);

            // La misma lista que `routes/web.php:212-216`. Queda duplicada a
            // proposito: unificarla toca el camino caliente de eventos, y eso
            // es otro ticket.
            $ipsInternas = array_values(array_filter(array_map(
                'trim',
                explode(',', (string) env('INTERNAL_IPS', ''))
            )));

            \App\Src\Funnel\EventRecorder::record(\App\Src\Funnel\EventRow::build([
                'session_id'   => $sesion,
                'event'        => $evento,
                'website_id'   => (int) config('services.bo.website_id'),
                'locale'       => (string) app()->getLocale(),
                'device'       => '',
                // La variante la decide el servidor, igual que en la ruta: sale
                // del id de sesion, que es HttpOnly.
                'variant'      => \App\Src\Funnel\VariantAssigner::for(
                    $sesion,
                    (string) config('funnel.experiment'),
                    (array) config('funnel.arms')
                ),
                'utm_source'   => $utm['utm_source'] ?? null,
                'utm_medium'   => $utm['utm_medium'] ?? null,
                'utm_campaign' => $utm['utm_campaign'] ?? null,
                'has_gclid'    => (bool) (session('gclid') ?: ($utm['gclid'] ?? null)),
                'is_internal'  => !empty($ipsInternas) && in_array($request->ip(), $ipsInternas, true),
                'customer_id'  => $customerId,
                'occurred_at'  => now()->format('Y-m-d H:i:s'),
            ]));
        } catch (\Throwable $e) {
            Log::channel('activity')->warning('funnel_event_servidor_rechazado', [
                'event' => $evento,
                'motivo' => mb_substr($e->getMessage(), 0, 300),
            ]);
        }
    }

    /**
     * Save Google Ads attribution data (same as conversie-pdf / contract-kit).
     * Stores gclid + UTM params linked to the customer_id so we can trace
     * which campaign/keyword brought each paying customer.
     */
    private function saveGoogleAdsDetails(array $utmParams, int $customerId): void
    {
        if (empty($utmParams)) {
            return;
        }

        if (\App\Models\GoogleAdsDetail::where('customer_id', $customerId)->exists()) {
            return;
        }

        try {
            \App\Models\GoogleAdsDetail::create([
                'customer_id'  => $customerId,
                'gclid'        => $utmParams['gclid'] ?? session('gclid', ''),
                'utm_source'   => $utmParams['utm_source'] ?? '',
                'utm_medium'   => $utmParams['utm_medium'] ?? '',
                'utm_campaign' => $utmParams['utm_campaign'] ?? '',
                'utm_term'     => $utmParams['utm_term'] ?? '',
                'utm_content'  => $utmParams['utm_content'] ?? '',
            ]);
        } catch (\Throwable $e) {
            Log::warning('saveGoogleAdsDetails failed', ['error' => $e->getMessage()]);
        }
    }

    private function getVadSessionData(): array
    {
        $vad = session('vad.used_vad', []);
        return [
            'bo_website_id' => (int) ($vad['bo_website_id'] ?? 0),
            'bo_vad_id'     => (int) ($vad['bo_vad_id'] ?? session('bo_vad_id', 0)),
            'bo_product_id' => null, // resolved by BO from the stripe product
        ];
    }

    /**
     * Generate a unique order number — same format as conversie-pdf:
     * unix_timestamp-ABC (3 random uppercase letters).
     */
    private function generateOrderNumber(): string
    {
        do {
            $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ';
            $rand  = '';
            for ($i = 0; $i < 3; $i++) {
                $rand .= $chars[random_int(0, 25)];
            }
            $orderNumber = time() . '-' . $rand;
        } while (Payment::where('order_number', $orderNumber)->exists());

        return $orderNumber;
    }

    /**
     * Save payment when trial charge succeeds — mirrors conversie-pdf's
     * savePaymentWhenStartTheProcess(). All fields populated from the
     * VAD route + StripeService so the BO has complete data.
     */
    private function savePaymentSuccess(int $customerId): int
    {
        $vad = $this->getVadSessionData();

        $vadProduct  = null;
        $boProduct   = null;
        $currencyId  = null;
        $boProductId = null;

        try {
            $vadProduct  = $this->stripeService->getVadProduct();
            $boProduct   = $this->stripeService->getBoProduct();
            $currencyId  = $vadProduct ? $vadProduct->currency_id : null;
            $boProductId = $vadProduct ? $vadProduct->bo_product_id : null;
        } catch (\Throwable $e) {}

        // Check if customer already has a payment (reuse like conversie-pdf)
        $payment = Payment::where('customer_id', $customerId)->first();
        $isNew   = !$payment;

        try {
            // product_id FK → `products` table (NOT bo_products).
            // Resolve from bo_stripe_products.product_id which maps correctly.
            $productId = null;
            try {
                $trialProduct = $this->stripeService->getTrialProduct();
                $productId = $trialProduct ? $trialProduct->product_id : null;
            } catch (\Throwable $e) {}

            $data = [
                'customer_id'         => $customerId,
                'payment_status_id'   => 4, // in progress (en_cours)
                'product_id'          => $productId,
                'currency_id'         => $currencyId ?? 2,
                'bo_website_id'       => $vad['bo_website_id'],
                'bo_vad_id'           => $vad['bo_vad_id'],
                'bo_product_id'       => $boProductId,
                'subscription_amount' => $boProduct ? $boProduct->subscription_price : null,
                'rebill_amount'       => $boProduct ? $boProduct->periodical_price : null,
                'vad'                 => session('vad.used_vad.vad_name'),
                'first_vad'           => session('vad.used_vad.vad_name'),
                'order_number'        => $isNew ? $this->generateOrderNumber() : ($payment->order_number ?: $this->generateOrderNumber()),
                'is_test'             => !app()->isProduction(),
            ];

            if ($isNew) {
                $payment = Payment::create($data);
            } else {
                $payment->update($data);
            }

            Log::info('Payment saved', [
                'id'            => $payment->id,
                'customer_id'   => $customerId,
                'order_number'  => $payment->order_number,
                'bo_website_id' => $vad['bo_website_id'],
                'vad'           => $data['vad'],
            ]);
            return $payment->id;
        } catch (\Throwable $e) {
            Log::error('savePaymentSuccess failed', ['error' => $e->getMessage(), 'customer_id' => $customerId]);
            return 0;
        }
    }

    private function savePaymentFailed(int $customerId, string $error): void
    {
        $vad = $this->getVadSessionData();

        try {
            $vadProduct    = $this->stripeService->getVadProduct();
            $boProduct     = $this->stripeService->getBoProduct();
            $trialProduct  = $this->stripeService->getTrialProduct();
            $currencyId    = $vadProduct ? $vadProduct->currency_id : null;
            $boProductId   = $vadProduct ? $vadProduct->bo_product_id : null;

            Payment::create([
                'customer_id'         => $customerId,
                'payment_status_id'   => 3, // failed
                'product_id'          => $trialProduct ? $trialProduct->product_id : null,
                'currency_id'         => $currencyId ?? 2,
                'bo_website_id'       => $vad['bo_website_id'],
                'bo_vad_id'           => $vad['bo_vad_id'],
                'bo_product_id'       => $boProductId,
                'subscription_amount' => $boProduct ? $boProduct->subscription_price : null,
                'rebill_amount'       => $boProduct ? $boProduct->periodical_price : null,
                'vad'                 => session('vad.used_vad.vad_name'),
                'first_vad'           => session('vad.used_vad.vad_name'),
                'order_number'        => $this->generateOrderNumber(),
                'error_return'        => Str::limit($error, 250),
                'is_test'             => !app()->isProduction(),
            ]);
        } catch (\Throwable $e) {
            Log::error('savePaymentFailed failed', ['error' => $e->getMessage()]);
        }
    }
}
