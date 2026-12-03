<?php

namespace Tests\Feature;

use App\Services\Payment\StripeService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * `getTrialProduct()` / `getPremiumProduct()` caían a "cualquier producto
 * activo de la cuenta" cuando se perdía la ruta VAD, sin mirar la moneda. Era
 * inofensivo mientras la cuenta de Stripe sólo tuviera productos en EUR. Con
 * una ruta HUF en la MISMA cuenta se vuelve una ruleta: un alemán puede salir
 * cobrado en forintos (y al revés).
 *
 * Patrón portado de contract-kit (`StripeService::resolveProduct`): tier 1 ruta
 * VAD, tier 2 `session('vad.currency_id')`, tier 3 país→moneda, tier 4 último
 * recurso. El tier 1 tiene que seguir dando exactamente lo mismo que antes.
 */
class StripeServiceProductCurrencyTest extends TestCase
{
    private const WEBSITE_ID = 6;
    private const ACCOUNT_ID = 11;

    private const CURRENCY_EUR = 2;
    private const CURRENCY_HUF = 6;

    // El producto HUF se crea con el id MÁS BAJO a propósito: es el que el
    // `->first()` sin filtro de moneda devolvía, o sea el bug.
    private const TRIAL_HUF = 1;
    private const PREMIUM_HUF = 2;
    private const TRIAL_EUR = 3;
    private const PREMIUM_EUR = 4;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'services.bo.website_id' => self::WEBSITE_ID,
        ]);

        // Las tablas bo_* viven en la base compartida `avocode`, que este repo
        // no migra. Mismo enfoque que AlreadyEntitledNoSecondChargeTest: un
        // sqlite en memoria con sólo las columnas que estos caminos tocan.
        Schema::create('bo_stripe_accounts', function (Blueprint $table) {
            $table->id();
            $table->integer('website_id')->nullable();
            $table->boolean('is_test')->default(0);
            $table->string('public_api_key')->nullable();
            $table->string('secret_api_key')->nullable();
            $table->string('webhook_secret')->nullable();
        });

        Schema::create('bo_stripe_products', function (Blueprint $table) {
            $table->id();
            $table->integer('bo_stripe_account_id')->nullable();
            $table->string('id_stripe_price')->nullable();
            $table->boolean('is_active')->default(1);
            $table->boolean('premium')->default(0);
            $table->timestamp('created')->nullable();
            $table->timestamp('modified')->nullable();
        });

        Schema::create('bo_vad_products', function (Blueprint $table) {
            $table->id();
            $table->integer('bo_vad_id')->nullable();
            $table->integer('currency_id')->nullable();
            $table->integer('bo_product_id')->nullable();
            $table->integer('account_id')->nullable();
            $table->integer('trial_product_id')->nullable();
            $table->integer('subscription_product_id')->nullable();
            $table->boolean('active')->default(1);
            $table->boolean('is_test')->default(0);
        });

        Schema::create('bo_payment_routes', function (Blueprint $table) {
            $table->id();
            $table->integer('bo_vad_product_id')->nullable();
        });

        // Vacía: VadRouter no encuentra reglas y devuelve su default, así que
        // getStripeAccount() cae a la cuenta por website_id + is_test.
        Schema::create('bo_vad_rules', function (Blueprint $table) {
            $table->id();
            $table->integer('website_id')->nullable();
            $table->integer('bo_vad_id')->nullable();
            $table->string('segment')->nullable();
            $table->string('currency')->nullable();
            $table->integer('currency_id')->nullable();
            $table->integer('weight')->default(1);
            $table->integer('priority')->default(1);
            $table->boolean('active')->default(1);
        });

        \DB::table('bo_stripe_accounts')->insert([
            'id' => self::ACCOUNT_ID,
            'website_id' => self::WEBSITE_ID,
            // El entorno de test resuelve is_test = 1.
            'is_test' => 1,
            'public_api_key' => 'pk_test_x',
        ]);

        \DB::table('bo_stripe_products')->insert([
            ['id' => self::TRIAL_HUF,   'bo_stripe_account_id' => self::ACCOUNT_ID, 'id_stripe_price' => 'price_trial_huf', 'is_active' => 1, 'premium' => 0],
            ['id' => self::PREMIUM_HUF, 'bo_stripe_account_id' => self::ACCOUNT_ID, 'id_stripe_price' => 'price_sub_huf',   'is_active' => 1, 'premium' => 1],
            ['id' => self::TRIAL_EUR,   'bo_stripe_account_id' => self::ACCOUNT_ID, 'id_stripe_price' => 'price_trial_eur', 'is_active' => 1, 'premium' => 0],
            ['id' => self::PREMIUM_EUR, 'bo_stripe_account_id' => self::ACCOUNT_ID, 'id_stripe_price' => 'price_sub_eur',   'is_active' => 1, 'premium' => 1],
        ]);

        \DB::table('bo_vad_products')->insert([
            [
                'id' => 50, 'bo_vad_id' => 30, 'currency_id' => self::CURRENCY_HUF,
                'account_id' => self::ACCOUNT_ID,
                'trial_product_id' => self::TRIAL_HUF, 'subscription_product_id' => self::PREMIUM_HUF,
                'active' => 1, 'is_test' => 1,
            ],
            [
                'id' => 51, 'bo_vad_id' => 30, 'currency_id' => self::CURRENCY_EUR,
                'account_id' => self::ACCOUNT_ID,
                'trial_product_id' => self::TRIAL_EUR, 'subscription_product_id' => self::PREMIUM_EUR,
                'active' => 1, 'is_test' => 1,
            ],
        ]);
    }

    private function service(): StripeService
    {
        return app(StripeService::class);
    }

    /** (d) Sin ruta VAD y con país EUR, NO puede salir el producto HUF. */
    public function test_el_trial_no_sale_en_otra_moneda_que_la_del_pais(): void
    {
        session(['country_code' => 'DE']);

        $this->assertSame(self::TRIAL_EUR, $this->service()->getTrialProduct()->id);
    }

    /** (d) Lo mismo para la suscripción. */
    public function test_la_suscripcion_no_sale_en_otra_moneda_que_la_del_pais(): void
    {
        session(['country_code' => 'DE']);

        $this->assertSame(self::PREMIUM_EUR, $this->service()->getPremiumProduct()->id);
    }

    /** Tier 3: tráfico HU sin ruta VAD resuelve a los productos HUF. */
    public function test_el_trafico_hu_sin_ruta_vad_resuelve_a_huf(): void
    {
        session(['country_code' => 'HU']);

        $this->assertSame(self::TRIAL_HUF, $this->service()->getTrialProduct()->id);
        $this->assertSame(self::PREMIUM_HUF, $this->service()->getPremiumProduct()->id);
    }

    /** Tier 2: la moneda de la sesión manda sobre el país. */
    public function test_la_moneda_de_la_sesion_manda_sobre_el_pais(): void
    {
        session(['country_code' => 'DE', 'vad.currency_id' => self::CURRENCY_HUF]);

        $this->assertSame(self::TRIAL_HUF, $this->service()->getTrialProduct()->id);
    }

    /** Tier 1 intacto: con ruta VAD en sesión gana la ruta, no la moneda del país. */
    public function test_la_ruta_vad_en_sesion_sigue_mandando(): void
    {
        \DB::table('bo_payment_routes')->insert(['id' => 900, 'bo_vad_product_id' => 50]);

        session(['country_code' => 'DE', 'bo_payment_route_id' => 900]);

        $this->assertSame(self::TRIAL_HUF, $this->service()->getTrialProduct()->id);
        $this->assertSame(self::PREMIUM_HUF, $this->service()->getPremiumProduct()->id);
    }
}
