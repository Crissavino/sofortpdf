<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * El modal de pago mostraba "280 Ft" en Hungría y cobraba en EUR: el 40% de
 * las tarjetas húngaras rechazaba con `card_not_supported`. Al dar de alta una
 * ruta VAD que cobra de verdad en HUF (trial 290 Ft, sub 14.990 Ft) aparecen
 * dos formas de mentir, y estos tests las fijan.
 *
 *   1. El override de moneda local (`$localCurrencyMap`, tasas congeladas)
 *      convierte el precio SEGÚN EL LOCALE DE LA URL. Con el precio ya en
 *      forintos haría 290 × 405 = 117.450 Ft, y agregaría abajo la nota
 *      "se te cobra 290 Ft" al lado de un 117.450 Ft. El override tiene que
 *      aplicarse sólo cuando la moneda REAL del cobro es distinta de la
 *      moneda local del locale.
 *
 *   2. El formateo era siempre con 2 decimales: "290,00 Ft" / "14.990,00 Ft".
 *      HUF no usa decimales.
 *
 * Lo que NO puede cambiar: un VAD en EUR bajo /hu/ sigue viendo el override en
 * Ft y la nota del cargo en euros, exactamente como hoy.
 */
class HufModalPricingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // El partial consulta bo_stripe_accounts dentro de un try/catch para
        // sacar la public key. Apuntamos a un sqlite en memoria sin tablas
        // para que ese camino falle solo y NUNCA toque la base compartida.
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
    }

    private function renderModal(array $pricing, string $locale = 'hu'): string
    {
        $this->app->setLocale($locale);

        return view('partials.payment-modal', ['pricing' => $pricing])->render();
    }

    private function eurPricing(): array
    {
        return [
            'trial'           => 0.69,
            'trial_marketing' => 2.00,
            'subscription'    => 39.90,
            'currency'        => 'EUR',
            'symbol'          => '€',
        ];
    }

    private function hufPricing(float $trialMarketing = 0.0): array
    {
        return [
            'trial'           => 290.0,
            'trial_marketing' => $trialMarketing,
            'subscription'    => 14990.0,
            'currency'        => 'HUF',
            'symbol'          => 'Ft',
        ];
    }

    /** (a) Hoy: /hu/ con cobro en EUR. El override y la nota siguen ahí. */
    public function test_locale_hu_cobrando_en_eur_sigue_mostrando_el_override_en_ft(): void
    {
        $html = $this->renderModal($this->eurPricing());

        // 0,69 × 405 redondeado al paso de 10 = 280.
        $this->assertStringContainsString('280 Ft', $html);
        // 2,00 × 405 redondeado al paso de 10 = 810 (precio tachado).
        $this->assertStringContainsString('810 Ft', $html);
    }

    /** (a) La nota del cargo real en EUR también sigue ahí. */
    public function test_locale_hu_cobrando_en_eur_sigue_mostrando_la_nota_del_cargo(): void
    {
        $html = $this->renderModal($this->eurPricing());

        $this->assertStringContainsString('<p class="spm-price-note">', $html);
        $this->assertStringContainsString(
            __('payment.charged_amount', ['price' => '0,69 €']),
            $html
        );
    }

    /** (b) Cobrando en HUF el precio se muestra tal cual, sin multiplicar. */
    public function test_locale_hu_cobrando_en_huf_no_multiplica_por_la_tasa(): void
    {
        $html = $this->renderModal($this->hufPricing());

        $this->assertStringContainsString('290 Ft', $html);
        // 290 × 405 = 117.450. Ninguna variante de ese número puede aparecer.
        $this->assertStringNotContainsString('117 450', $html);
        $this->assertStringNotContainsString('117.450', $html);
        $this->assertStringNotContainsString('117450', $html);
    }

    /** (b) Y sin la nota "se te cobra X": X es el número que ya se muestra. */
    public function test_locale_hu_cobrando_en_huf_no_muestra_la_nota_del_cargo(): void
    {
        $html = $this->renderModal($this->hufPricing());

        $this->assertStringNotContainsString('<p class="spm-price-note">', $html);
    }

    /** (c) HUF se formatea sin decimales, en la línea de precio y en el botón. */
    public function test_huf_se_formatea_sin_decimales(): void
    {
        $html = $this->renderModal($this->hufPricing());

        $this->assertStringContainsString('290 Ft', $html);
        $this->assertStringNotContainsString('290,00 Ft', $html);
        // La suscripción aparece en el texto de T&C vía $subscriptionPriceFormatted.
        $this->assertStringContainsString('14.990 Ft', $html);
        $this->assertStringNotContainsString('14.990,00 Ft', $html);
    }

    /** (c) El tachado en HUF, cuando está cargado, también va sin decimales. */
    public function test_el_tachado_en_huf_va_sin_decimales(): void
    {
        $html = $this->renderModal($this->hufPricing(490.0));

        $this->assertStringContainsString('490 Ft', $html);
        $this->assertStringNotContainsString('490,00 Ft', $html);
    }

    /** EUR intacto: /de/ sin override sigue con 2 decimales y símbolo €. */
    public function test_locale_de_en_eur_no_cambia(): void
    {
        $html = $this->renderModal($this->eurPricing(), 'de');

        $this->assertStringContainsString('0,69 €', $html);
        $this->assertStringContainsString('2,00 €', $html);
        $this->assertStringContainsString('39,90 €', $html);
        $this->assertStringNotContainsString('Ft', $html);
    }

    /** Los otros locales con override (cs/pl/ro) no se tocaron. */
    public function test_locale_cs_en_eur_sigue_con_el_override_en_czk(): void
    {
        $html = $this->renderModal($this->eurPricing(), 'cs');

        // 0,69 × 25 redondeado al paso de 1 = 17.
        $this->assertStringContainsString('17 Kč', $html);
        $this->assertStringContainsString('<p class="spm-price-note">', $html);
    }
}
