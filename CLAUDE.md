# sofortpdf — operating context

PDF conversion SaaS targeting EU (HU, CZ, PL, DE primary; EN global).
Stack: Laravel 8.75 (PHP 8), MySQL, Tailwind CSS, vanilla JS in the
modal. Deployed to a single AWS-region nginx + php-fpm box.

---

## Working rules (read first, every time)

→ **think before coding**
state your assumptions, ask when unsure. never guess.

→ **simplicity first**
write the minimum code that solves the problem. no abstractions
nobody asked for.

→ **surgical changes**
don't touch code unrelated to the request. every changed line must
trace back to what was asked.

→ **goal-driven execution**
turn vague instructions into verifiable success criteria before
writing a single line.

---

## Deploy workflow (NEVER edit on the server)

1. Edit locally.
2. `git add` only the files relevant to the change. Never `git add .`
   (untracked CSVs and ad assets live in the repo root).
3. `git commit` + `git push origin main`.
4. Pull on server + clear caches:
   ```
   ssh sofortpdf 'cd /var/www/sofortpdf && sudo git pull \
     && sudo php artisan view:clear \
     && sudo php artisan config:clear'
   ```
5. Add `route:clear && route:cache` only when routes/web.php changed.
6. Smoke check all 5 locales:
   ```
   for u in https://sofortpdf.com/{hu,cs,pl,en}/pdf-to-word https://sofortpdf.com/de/pdf-zu-word; do
     echo "$(curl -so/dev/null -w%{http_code} $u)  $u"
   done
   ```

**Post-deploy**: después de cada deploy exitoso, guardar una entrada en memoria (`~/.claude/projects/.../memory/`) con fecha (YYYY-MM-DD), qué se deployó (1-3 líneas), y commits incluidos (hashes abreviados).

**`.env` is NOT in git.** To change it, ssh in and edit directly,
then `config:clear`. Confirm the change with `grep ^KEY .env`.

### `TRIAL_MARKETING_PRICE_<ISO>` — el precio tachado por moneda

`TRIAL_MARKETING_PRICE` (default `2.00`) es **un único valor en EUR**: es el
precio tachado del trial en el modal. Con un VAD que cobra en otra moneda ese
número no significa nada — contra un trial de 290 Ft un tachado de "2 Ft" es
absurdo y además deja `$hasTrialDiscount` en false, porque compara magnitudes
de monedas distintas.

Por eso `ResolveVad::trialMarketingPrice()` lee, para toda moneda distinta de
EUR, `TRIAL_MARKETING_PRICE_<ISO>`: `TRIAL_MARKETING_PRICE_HUF`,
`TRIAL_MARKETING_PRICE_RON`, etc. **Si no está cargada devuelve 0**, que es el
caso "sin tachado": el modal muestra sólo el precio real, sin precio barrido ni
porcentaje de descuento. EUR no cambia: sigue leyendo `TRIAL_MARKETING_PRICE`
con el mismo default.

**Pendiente en el server**: cuando entren las filas HUF del BO hay que cargar
`TRIAL_MARKETING_PRICE_HUF` en el `.env` (con el trial a 290 Ft, algo del orden
de `790`) y correr `config:clear`. Sin eso la ruta HUF funciona, pero el modal
sale sin tachado.

Ojo con la caché de sesión: `vad.pricing` se guarda en la sesión, así que un
visitante que ya tenía precios resueltos no ve el cambio hasta que expire.

---

## CSS build

Mix is configured (`webpack.mix.js`) but **never used** — laravel-mix 6
breaks on Node 22 with a ProgressPlugin schema mismatch. The actual
build runs Tailwind CLI directly:

```
npx tailwindcss -i ./resources/css/app.css -o ./public/css/app.css --minify
# or: npm run build:css
```

`public/css/app.css` IS committed (~49KB minified). No npm step on
the server — the deploy pulls the prebuilt file. Cache-busted via
`filemtime()` query in `layouts/app.blade.php`.

If a new dynamic class appears in a blade that wasn't scanned
before, run `npm run build:css` locally, commit `public/css/app.css`,
deploy. The `content` array in `tailwind.config.js` already scans
`resources/views/**`, `resources/js/**`, `app/**`, `config/tools*.php`.

---

## Where things live

| File | What |
|---|---|
| `app/Http/Controllers/Api/PaymentController.php` | 3-step modal flow (create-customer → pay-trial → create-subscription). Has the email-already-subscribed pre-flight and idempotency guards on steps 2 + 3. |
| `app/Http/Middleware/ResolveVad.php` | Per-request VAD resolution. Tier 1 looks up `bo_payment_routes` by IP, Tier 2 looks up `customers` + their payments, Tier 3 calls `VadRouter`. Sets `cameFromAds`, country code, shares pricing/company with views. |
| `app/Services/Payment/StripeService.php` | Resolves Stripe account, products, pricing from the VAD route. Has lazy-VAD fallback + active-rule check for stale session VADs. |
| `app/Services/Payment/VadRouter.php` | Weighted, country-segmented selection from `bo_vad_rules`. |
| `app/Services/Payment/Gateways/StripeGateway.php` | Forwards each payment step to the BO. Has retry-once on Stripe `lock_timeout`. |
| `app/Http/Controllers/WebhookController.php` | Proxies Stripe webhooks to the BO. Returns 503 on BO failure so Stripe re-delivers. |
| `app/Models/Customer.php` | `hasSofortpdfSubscription()` = any payment with `payment_status_id=2`. |
| `app/Services/PaywallBypass.php` | Env-based bypass (`PAYMENT_BYPASS`, `PAYMENT_BYPASS_IPS`). Off in prod. |
| `resources/views/partials/payment-modal.blade.php` | The whole modal: HTML + CSS + JS in one ~1240-line file. Stripe Elements, local-currency price display, "buried" T&C copy, `localizeError()` mapping `card_declined` and `already_subscribed` codes. |
| `resources/views/layouts/app.blade.php` | Header, footer, language switcher, GTM, Cookiebot, lucide icons. |
| `routes/web.php` | Root geo-redirect (IP → locale), `{locale}` prefix group (`de\|en\|hu\|cs\|pl`), API endpoints. |
| `config/locales.php` | Per-locale tool slugs, titles, aliases, auth slugs, legal slugs. |
| `config/tools_{en,de,hu,cs,pl}.php` | Per-tool h1/h2/description/action_label per locale. |
| `config/company.php` | Company profiles (AVOCODE=1, KIWIKODE=2, JACKCODE=3). |

---

## Payment architecture (the complicated part)

Sofortpdf does **not** talk to Stripe directly. All Stripe calls go
through a shared back-office at `https://avocode-bo.online`:

```
JS modal → /api/payment/create-customer    → StripeGateway → BO → Stripe
        → /api/payment/pay-trial           → ...
        → /api/payment/create-subscription → ...
```

Webhooks: `POST /stripe/webhook` (AVOCODE account) and
`POST /stripe/webhook-jack` (JACKCODE account). The controller is a
fine proxy — BO does signature verification, customer resolution,
subscription updates, lifecycle emails.

Each visitor gets routed to a **VAD** (Avocode SRL legal entity vs
JackCode FZCO vs others) based on `bo_vad_rules` filtered by country
segment + weight. The VAD points at a `bo_stripe_account`, which has
the actual Stripe API keys. Multiple Stripe accounts per website are
supported — that's why `getStripeAccount()` must NOT fall back to
"first by PK", which silently selects JACKCODE when AVOCODE was
intended.

**Current VAD state for sofortpdf (website_id=6):**
- Rule 21 (`bo_vad_id=30`, AVOCODE Romania) — **active** ✅
- Rule 20 (`bo_vad_id=29`, JACKCODE Dubai) — inactive since 2026-05-07
- Existing JACKCODE subscriptions stay on that account forever
  (Stripe doesn't move customers). Only NEW charges go to AVOCODE.

**Idempotency contract (post-Lenka incident on 2026-05-15):**
- `createCustomer`: pre-flight 409 if email already has active sub
  (returns `error.code = already_subscribed`).
- `payTrial`: returns cached `{success: true, paymentIntent: null,
  duplicate: true}` if same customer has a status=2 payment within
  the last 30 minutes.
- `createSubscription`: same idea but additionally requires
  `last_four_digit` populated (= step 3 already ran for this trial).

---

## Database & external services

**Shared MySQL `avocode` DB** (`13.49.227.149`, user `sofortpdf`,
password in server `.env` as `DB_PASSWORD`):
- `customers`, `payments`, `subscriptions` — shared across all
  brands. Scoped by `website_id` (= 6 for sofortpdf).
- `bo_websites` — sofortpdf has TWO rows (id=18 JACKCODE, id=19
  AVOCODE), both `bo_websites.website_id=6`.
- `bo_vads`, `bo_vad_rules`, `bo_vad_products`, `bo_stripe_accounts`,
  `bo_stripe_products`, `bo_stripe_customers`, `bo_payment_routes`.

**Editable projects:** only `saas/sofortpdf` and
`saas/conversion-service`. Everything else under `saas/*`
(`conversie-pdf`, `convierte-pdf`, `contract-kit`, `device-finder`,
`avocode-bo`, …) is read-only reference — useful for pattern lookups
but never edit.

**SSH aliases** (`~/.ssh/config`):
- `sofortpdf` — prod app server (nginx, php-fpm, /var/www/sofortpdf)
- `conversion-service` — Docker host (`pdf-service-app` container)
- `avocode-db` — DB host (rarely needed; prefer mysql client through
  the app server)
- `avocode-bo` — BO server (read-only)

**Stripe accounts:** AVOCODE = `avocode.srl@gmail.com`, JACKCODE =
`jackcode.fzco@gmail.com`. Logging in to the dashboards requires
those mailboxes.

---

## El scheduler del server, y cómo correr artisan ahí

**`php artisan` NO corre como `ubuntu` en este server.** `ubuntu` no puede
escribir `storage/logs/laravel.log` ni `~/.config/psysh`, así que cualquier
comando estalla con un error de log que no tiene nada que ver con lo que se
preguntó — y `tinker` ni arranca. La forma que funciona:

```
ssh sofortpdf 'cd /var/www/sofortpdf && sudo -u www-data env HOME=/tmp php artisan <cmd>'
```

El `env HOME=/tmp` es por psysh. Perder diez minutos con esto es gratis si
está escrito, y carísimo si no.

**El scheduler existe desde el 2026-11-05 y antes NO existía.**
`/etc/cron.d/sofortpdf-scheduler`, cada minuto, **como `www-data`** por lo de
arriba:

```
* * * * * www-data cd /var/www/sofortpdf && /usr/bin/php artisan schedule:run \
    >> /var/www/sofortpdf/storage/logs/scheduler.log 2>&1
```

Tres cosas que no son obvias:

- **La salida va a un archivo y NO a `/dev/null`.** Es la lección del caso que
  lo motivó: `funnel:report` reporta sus errores por `stdout`, así que con
  `/dev/null` el embudo estuvo **once días** roto sin una sola línea en ningún
  log. Un cron silencioso es un cron que no se puede diagnosticar.
- **Al instalarlo se despertó todo lo que estaba en `schedule()` y nunca había
  corrido.** A las 03:00 del día siguiente `sofortpdf:sync-subscriptions` tiró
  una `PDOException`: consultaba tres columnas que la tabla compartida
  `subscriptions` no tiene, o sea no podía haber funcionado nunca. Se quitó
  (`tests/Unit/Console/ScheduledCommandsTest.php` fija ahora el conjunto exacto
  de agendados, justamente para que esto no vuelva a pasar).
- **Falta el `logrotate`.** Ese log crece ~58 KB/día para siempre, porque
  `schedule:run` imprime una línea por minuto aunque no haya nada que correr.
  En este grupo ya hubo un `laravel.log` de 273 MB. Pendiente, a mano.

## El embudo por sesión (`funnel_events`)

**El flag arranca apagado y eso es deliberado.** Con
`FUNNEL_EVENTS_ENABLED=false` no se setea cookie, no se escribe una fila y el
camino del request es idéntico al de antes de que el código existiera — hay un
test que lo asevera. El riesgo está concentrado en el flip, que es una variable
y se revierte con otra.

El orden para prenderlo: deployar apagado → smoke de los cinco locales →
`FUNNEL_EVENTS_ENABLED=true` en el `.env` del server → `config:clear` → smoke
otra vez → mirar el p95 del checkout y el contador de descartes que
`funnel:report` informa en cada corrida.

Variables: `FUNNEL_EVENTS_ENABLED`, `FUNNEL_EVENTS_RETENTION_DAYS` (90, ver
`config/funnel.php`), `FUNNEL_EVENTS_COOKIE`, `FUNNEL_EVENTS_EXPERIMENT`,
`FUNNEL_EVENTS_ARMS`. **El `.env` no está en git**: se edita por ssh.

**`.env.example` dice `DB_DATABASE=avocode_production` y está MAL** — el server
usa `avocode`, como dice la sección de arriba. El grant del usuario es
exactamente `ALL PRIVILEGES ON \`avocode\`.*`, así que con cualquier otro
nombre de esquema un `migrate` falla **por permisos** y el error no dice nada
del esquema.

---

## Logging conventions

- `.env` has `LOG_LEVEL=error` — `Log::info()` and `Log::warning()`
  do NOT reach `laravel.log`. Don't trust laravel.log for routine
  signals; it surfaces errors only.
- Real funnel telemetry lives in `storage/logs/activity-YYYY-MM-DD.log`
  via the `activity` channel (`Log::channel('activity')->info(...)`).
- `client_event` entries there: `file_uploaded`,
  `payment_modal_opened`, `payment_attempted`, `webhook_received`.
- nginx access log: `/var/log/nginx/access.log` (need `sudo`).
  El tamaño de la respuesta de `pay-trial` dice el desenlace, porque
  el status es 200 en los dos casos. **Medido el 2026-11-26 sobre 14
  días: `1688` = alta, y los rechazos son cortos (`150`, `184`,
  `221`).** Un cuerpo de ~6900 aparece suelto (2 casos en 14 días) y
  no está identificado.

  **Este número caduca con cualquier cambio del JSON de respuesta, y
  nada avisa** — el `1505`/`357` que decía acá antes ya no existía y
  hacía que el grep no encontrara ni un pago. Volver a derivarlo así,
  que no depende de ningún tamaño: contar los rechazos de un día en
  `laravel.log` (son el único error que escribe, `payTrial failed`) y
  buscar qué tamaño aparece ese día esa cantidad de veces. El resto
  de los `pay-trial` del día son las altas.

  ```
  sudo zgrep -h pay-trial /var/log/nginx/access.log* \
    | awk '{split($4,a,":"); print substr(a[1],2), $9, $10}' \
    | sort | uniq -c
  ```

To temporarily bump visibility, set `LOG_LEVEL=warning` in `.env` —
catches lock_timeout retries and idempotency guard fires.

---

## Common pitfalls

1. **MySQL shell expansion.** When inserting a bcrypt hash via
   `mysql -e "..."`, bash eats `$2y$10$` as variable refs and
   silently truncates the hash. Always use stdin/heredoc:
   ```
   ssh sofortpdf "mysql -h ... avocode" <<SQL
     UPDATE customers SET password = '\$2y\$10\$...' WHERE ...;
   SQL
   ```

2. **Session-cached VAD survives DB changes.** A user's session
   cookie carries `bo_payment_route_id` from a previous visit. If
   you flip a `bo_vad_rules.active`, returning visitors keep paying
   the old VAD until session expires. `getStripeAccount()` already
   validates the cached VAD against `active=1` and forgets stale
   ones — but `bo_payment_routes` rows for an IP also need cleaning
   to fully reset a specific IP (`DELETE FROM bo_payment_routes
   WHERE ip = '…' AND bo_website_id IN (18,19)`).

3. **PRESERVE session VAD on login.** `Auth::login()` regenerates
   the session and would wipe `vad.*` keys without the snapshot/
   restore pattern in `createCustomer`. Don't refactor that away.

4. **Cloudflare IS in front. TrustProxies ahora SÍ está configurado**
   (desde el 2026-12-03; CF entró alrededor del 2026-06-08 — semana
   24 en `bo_payment_routes`).
   - Hasta esa fecha `TrustProxies::$proxies` era `null`, así que
     `$request->ip()` devolvía el **edge de Cloudflare**, no el
     visitante. Eso envenenaba `ResolveVad::findExistingVadByIp()`
     (Tiers 1 + 2): el pool de edges es chico y muy reusado, y como
     el Tier 1 consulta `bo_payment_routes WHERE ip = …` **sin
     ninguna ventana de tiempo**, la mayoría de los visitantes
     heredaba la ruta de un desconocido y `selectVad($country)`
     nunca se llamaba. Medido el 2026-12-03: **28 rutas nuevas en
     24 h** contra cientos de visitas, y el cliente 79295 (`hu`)
     pagó en EUR el mismo día en que la regla HUF estaba activa.
   - La detección de país **nunca estuvo rota**: `GetIpInformation`
     lee `HTTP_CF_IPCOUNTRY` / `HTTP_CF_CONNECTING_IP` directo de
     `$_SERVER`, sin pasar por TrustProxies.
   - Los rangos viven en **`config/proxies.php`** (`proxies.trusted`),
     con default hardcodeado y override por `TRUSTED_PROXIES` en el
     `.env` (coma-separado). **Nunca `'*'`**: el origin
     (`13.60.11.219`) sigue contestando en 80/443 si se saltea CF, y
     con `'*'` cualquiera podría falsificar su IP y su país.
   - El header que gana es **`X-Forwarded-For`**:
     `Request::getClientIp()` sólo mira el set de headers confiados
     y `CF-Connecting-IP` no tiene constante en Symfony. CF **agrega**
     al XFF que mandó el cliente, así que lo falsificado queda a la
     izquierda y Symfony se queda con el hop no-confiado más a la
     derecha — el visitante real.
   - **`X-Forwarded-Host` queda deliberadamente afuera.** CF no lo
     manda, así que uno puesto por el cliente llega intacto; con el
     proxy confiado, confiarlo dejaría mover `$request->getHost()` y
     toda URL generada (y `TrustHosts` está comentado en el Kernel).
     Para lograrlo `$headers` es `HEADER_X_FORWARDED_AWS_ELB`, que a
     pesar del nombre es exactamente `FOR|PROTO|PORT` (`0b0011010`):
     es el **único** bitmask multi-header que el `switch` de
     `getTrustedHeaderNames()` acepta — cualquier otra combinación
     cae en su `default:` y vuelve a meter HOST.
   - **Pendiente, no hecho acá**: cerrar el Security Group de AWS a
     los rangos de Cloudflare. Mientras el origin sea alcanzable
     directo, el país **sigue siendo falsificable** pegándole al
     origin con un `CF-IPCountry` forjado, porque
     `GetIpInformation` no valida de quién viene ese header.

   **Refrescar los rangos de Cloudflare** (cambian con el tiempo, y
   nada avisa). Los del repo se bajaron el **2026-12-03**:
   ```
   curl -s https://www.cloudflare.com/ips-v4   # 15 rangos
   curl -s https://www.cloudflare.com/ips-v6   # 7 rangos
   # (o https://api.cloudflare.com/client/v4/ips en JSON)
   ```
   Comparar con `config/proxies.php`, actualizar la lista **y la
   fecha del comentario**, correr
   `tests/Feature/TrustProxiesCloudflareTest.php`, deployar con
   `config:clear`. Si aparece un rango nuevo y no se puede deployar
   ya, el atajo es `TRUSTED_PROXIES=…` en el `.env` del server (gana
   sobre el default) + `config:clear`.

5. **The BO is not idempotent.** Every call to pay-trial creates a
   new Stripe charge; every call to create-subscription creates a
   new Stripe subscription. That's why the server-side guards in
   `PaymentController` are non-negotiable.

6. **`payment_status_id` is the source of truth.** `=2` means
   "active/trialing", `=3` means "terminated", `=4` means
   "pending/failed". Anything else = inactive. Webhooks may take
   minutes to land — be patient.

7. **localStorage / browser cache of the HTML landing.** Returning
   visitors hit the API without re-rendering the landing first
   (`ResolveVad` middleware never runs). Lazy VAD resolution inside
   `getStripeAccount()` covers this case — don't remove it.

8. **Stripe webhook IPs.** `54.187.*` and `3.18.*` ranges are
   Stripe — don't filter them out when grepping for "real" traffic.

---

## Useful queries / one-liners

**Daily funnel snapshot:**
```
ssh sofortpdf 'cd /var/www/sofortpdf/storage/logs && for d in $(date -u -d "6 days ago" +%Y-%m-%d) ... ; do
  u=$(grep -hc file_uploaded activity-$d.log 2>/dev/null)
  m=$(grep -hc payment_modal_opened activity-$d.log 2>/dev/null)
  a=$(grep -hc payment_attempted activity-$d.log 2>/dev/null)
  echo "$d  u=$u m=$m a=$a"
done'
```

**Recent conversions:**
```sql
SELECT p.id, c.email, c.ip, v.name AS vad, p.bo_website_id, p.create_time
FROM payments p
LEFT JOIN customers c ON c.id = p.customer_id
LEFT JOIN bo_vads v ON v.id = p.bo_vad_id
WHERE p.bo_website_id IN (18, 19)
  AND p.create_time >= DATE_SUB(NOW(), INTERVAL 7 DAY)
  AND p.payment_status_id = 2
ORDER BY p.create_time DESC;
```

**Active VAD rules for sofortpdf:**
```sql
SELECT r.id, r.bo_website_id, r.segment, r.currency, v.name AS vad, r.weight, r.priority, r.active
FROM bo_vad_rules r LEFT JOIN bo_vads v ON v.id = r.bo_vad_id
WHERE r.website_id = 6 ORDER BY r.active DESC, r.priority DESC;
```

**Guard fires (post-Lenka):**
```
ssh sofortpdf 'grep -hc "duplicate detected" /var/www/sofortpdf/storage/logs/laravel.log;
              grep -hc "email already has active subscription" /var/www/sofortpdf/storage/logs/laravel.log'
```

**Webhook AVOCODE vs JACKCODE today:**
```
ssh sofortpdf 'grep webhook_received /var/www/sofortpdf/storage/logs/activity-$(date -u +%Y-%m-%d).log | grep -oE "\"jack\":[a-z]+" | sort | uniq -c'
```

---

## Live testing

`agent-browser` is installed and can drive a real browser session:
```
npx agent-browser --session foo open https://sofortpdf.com/hu/pdf-to-word
npx agent-browser --session foo snapshot -i
npx agent-browser --session foo eval 'window.SofortpdfPaymentModal.open({file: new File(["x"],"t.pdf"), filename:"t.pdf"})'
npx agent-browser --session foo screenshot /tmp/out.png
npx agent-browser --session foo close
```

For unit smoke / sanity, the local dev server can't reach the prod
DB — `php artisan view:cache` is enough to catch blade syntax errors.

---

## Memory of recent incidents (don't repeat them)

- **2026-05-07 AVOCODE cutover.** Switched all new payments from
  JACKCODE to AVOCODE. Required a `getStripeAccount()` rewrite that
  no longer trusts `->first()` ordering, plus a stale-session-VAD
  invalidation. Pre-existing JACKCODE subs stay forever.
- **2026-05-15 Lenka triple-pay.** A real user paid the trial 3
  times in 4 minutes (re-opened the modal, no UX signal of success).
  Triggered the idempotency guards + the email-already-subscribed
  pre-flight. Manual cleanup needed in Stripe (cancel extras,
  refund duplicates).
- **2026-05-21 BO webhook timeout.** A single cURL timeout to the
  BO silently dropped a Stripe event because we used to always
  return 200. Now we return 503 on BO failure → Stripe retries.

---

## Test login

Internal test account with paywall bypass via a fake active
payment row (no real Stripe customer behind it, `is_test=1`):
- Email: `cris@sofortpdf.com`
- Password: stored in your password manager (last regenerated
  2026-05-15). If lost, regenerate via the SQL helper used at the
  time (see git log for `password_hash` insert pattern).

Use this account for any visual / paywall test instead of issuing
real €0.69 charges.
