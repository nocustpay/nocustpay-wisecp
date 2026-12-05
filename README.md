# NoCustPay for WiseCP

Accept crypto payments in WiseCP V5 through NoCustPay. A payment module (`PaymentGatewayModule`) that redirects the customer to the NoCustPay checkout and confirms the payment from the signed webhook and from the customer's return. Licence GPL-2.0-or-later.

## Requirements

- WiseCP V5
- PHP 8.2 or newer with `ext-curl` and `ext-json`
- MySQL or MariaDB (the module takes a `GET_LOCK` per checkout)

## Install

1. Inside this folder run `composer install --no-dev --optimize-autoloader`. The SDK lands in `coremio/modules/Payment/NoCustPay/vendor/`.
2. Zip the `coremio/` folder so the archive starts at `coremio/`. Leave out `composer.json`, `composer.lock`, `README.md`, `CHANGELOG.md`, `.gitignore` and any `.DS_Store` files.
3. Upload and extract it in the WiseCP root (or upload it in the panel's module installer), then open Settings > Payment Methods, enable NoCustPay Crypto and fill in the settings.

## Configure

| Setting | Notes |
|---|---|
| API key | needs `payments:read` and `payments:write`; password field, never filled back in (the placeholder shows `********` once a key is saved); leave blank to keep the saved key |
| Webhook signing secret | the webhook secret from the Webhooks page of the NoCustPay dashboard; same handling |
| Sandbox mode | off by default; on, the module calls the NoCustPay sandbox API, so use your sandbox API key and webhook secret. Payments are simulated and no real money moves |
| Pay button label | optional text on the pay button; blank shows `Pay with NoCustPay` (the `pay-button` language string) |
| Webhook URL | read-only; the module's callback address, sent to NoCustPay with every checkout session |
| Debug log | off by default; writes ids and statuses to the PHP error log |

The method name and description shown to customers come from the module's language files (`lang/en.php`: `invoice-name`, `option-name`, `description`), defaulting to `Crypto (USDT, USDC, ETH, BTC)` and `Pay with crypto through NoCustPay.` Add a `lang/<code>.php` to translate them. API failures are always written to the PHP error log. WiseCP modules have no admin notice area.

Blank keeps the saved value: the core's `controller_settings()` saves every declared key, so a blank password field would overwrite the stored secret. The module overrides `controller_settings($extraFields = []): array` and puts the saved `api_key` / `webhook_secret` back into the posted `fields` when the posted value is blank or masked (starts with `*`).

Keep the site address (scheme and host) the same once you take payments. Sessions are bound to its site fingerprint, so after a change the webhook and the return ignore sessions created before it.

## Testing

Turn on Sandbox mode and use your NoCustPay sandbox API key and webhook secret, or test against the live API with a live key. Run WiseCP behind ngrok (`ngrok http <port>`) so NoCustPay can deliver webhooks to the callback URL. Set the WiseCP site address to the ngrok URL and use it for the whole test.

## Data sent to NoCustPay

- The name and email from the client profile, the checkout total and currency, and `Checkout #<id> - <host>`.
- The checkout id (`metadata.invoice_id`) and the external id `wisecp-<site fingerprint>-<checkout id>-<amount>-<currency>`.
- The plugin version, a site fingerprint (`site`: `Site::fingerprint()` of the origin of `$this->links['callback']`), and the return URL (used as success, cancel and webhook URL).

The webhook and the return ignore sessions whose `site` differs, so another WiseCP on the same NoCustPay account cannot touch these checkouts. WiseCP documents no site-URL constant for modules, so the origin of the core-built callback link stands in for the site address; two installs on one host and scheme share a fingerprint.

## How a payment is confirmed

`area()` creates a checkout session and shows a pay button. It never redirects by itself, because WiseCP also renders `area()` on the invoice page; the customer leaves for NoCustPay only on a click.

- The API returns the existing session for a known external id. When it is expired or cancelled, or was created before the checkout's `cdate` (a checkout id reused after a restore), a new session is created once with `-<unix time>` appended.
- A pending session sends the customer to its checkout. A paid, overpaid or underpaid one sends the customer to the return route with its `session_id`, which confirms it.

Both the signed webhook (POST, read with `Webhook::receive()`) and the customer's return (GET with `session_id`, which retrieves the checkout session) reach `callback()`. The return route is also the cancel URL, so a cancelled checkout is handled the same way.

Before deciding, `callback()` takes the MySQL lock `nocustpay_wisecp_<checkout id>` (`WDB::query('SELECT GET_LOCK(...)')`). The lock is held until the end of the request, so the core's `settle_checkout()` runs inside it, and a parallel webhook and return run one after the other. Under the lock the module re-reads the checkout and treats a `paid` checkout as already recorded. The core also skips paid checkouts and de-duplicates on `Transaction ID`, which is the session id (the same id the webhook carries).

- Pending: `pending` with "Awaiting payment confirmation from NoCustPay."
- Checkout already paid: `successful` with the `Transaction ID` and no `paid` amount, so nothing is booked again.
- Paid or overpaid: `successful` with the `Transaction ID` and the `paid` amount and currency id when the currency and amount match the checkout; overpaid is logged. On a mismatch, `pending` with the note logged, so nothing is booked.
- Underpaid: `pending` with the note logged; nothing is booked until someone reviews it.
- Expired or cancelled: `error` with the note, WiseCP's failed-payment result, which the core logs and shows on the failed page.

The webhook answers `401` for a bad signature, `404` for an unknown checkout, `503` while the lock is busy, `500` when processing throws (so NoCustPay retries) and `200` otherwise. The return shows the awaiting message while the lock is busy. Notes name the NoCustPay id and status; webhook notes add the received amount, coin, network and transaction.

## To verify on a licensed install

- `WDB::query()` returns a `PDOStatement` for `SELECT GET_LOCK(...)` from a payment module, and the shutdown release runs while the connection is open.
- `get_checkout($id)` returns a falsy value for an unknown id, and the checkout regardless of its status, with `status` equal to `paid` once paid and a `cdate` creation time.
- The `paid` shape: `['amount' => float, 'currency' => int]`, with the currency id from `checkout_currency()`.
- `checkout_total()` and `checkout_currency()` equal the amount and currency passed to `area()`. Leave commission and forced currency at their defaults; otherwise the amount check reports a mismatch.
- `cid_convert_code()` turns a currency id into an ISO code.
- `pending` leaves the checkout unchanged and shows an "awaiting payment" page, and `error` (expired or cancelled) does not block a later successful payment of the same checkout.
- `area()` returning `''` with `$this->error` set shows that message to the customer.
- The `output` field type reads its markup from `value`, and `$this->links['callback']` is available in the admin settings screen.
- `$this->links['callback']` has the same scheme and host in `area()`, the webhook and the return, so the `site` fingerprint matches.
- `HTTP_X_WEBHOOK_SIGNATURE` reaches PHP and the callback dispatcher passes POST bodies through without redirecting.
- `vendor/` lives inside the module folder and is loaded with `require_once`; confirm the core's module loader does not choke on it.

## Releasing

`.github/workflows/release.yml` builds the zip and publishes it to the CDN (`https://cdn.nocustpay.com`).

1. Bump the version in the plugin's own files and add a `## <version>` section to `CHANGELOG.md`; the workflow stops without it.
2. Push a tag `v<version>`, for example `v1.0.1`. The workflow uploads `plugins/wisecp/<version>/wisecp-<version>.zip` (never overwritten), refreshes `plugins/wisecp/latest/wisecp.zip` and this plugin's entry in `plugins/manifest.json`, and creates a GitHub release with the zip and the changelog section.

To check a build first, run the workflow by hand (Actions > release > Run workflow) with a version; "Dry run" is on by default. The `cdn` environment holds the bucket secrets `S3_ENDPOINT`, `S3_BUCKET`, `AWS_ACCESS_KEY_ID` and `AWS_SECRET_ACCESS_KEY`, and the variable `S3_REGION`.
