# Blokbay Crypto Payments for FOSSBilling

> **Decentralized crypto payment gateway** by [Blokbay](https://blokbay.com/crypto-payment-gateway): non-custodial, each payment is settled on the blockchain and goes straight to your own wallet, never to a Blokbay wallet. The 1% fee is withheld in the same transaction.

Payment gateway for [FOSSBilling](https://fossbilling.org) that lets clients pay invoices in crypto with [Blokbay](https://blokbay.com).

- Coins: USDC, USDT, ETH, BTC and SOL (the client picks one on the Blokbay payment page).
- Non-custodial: funds go straight to your own wallet, Blokbay never holds them.
- Invoice currencies: USD, EUR, GBP, CHF, JPY, CAD, AUD, SGD, HKD, AED. The amount and currency of the invoice are sent as they are; the client pays the equivalent in crypto at the current rate.
- Signed webhooks (HMAC-SHA256) mark the invoice as paid. Every payment is read again from the Blokbay API before it is applied, and it is recorded only once.
- One-time payments (no subscriptions).

Requires FOSSBilling 0.8.9 or a later 0.8.x release and a Blokbay account.

## Installation

1. Download `blokbay-fossbilling-<version>.zip` from the [latest release](https://github.com/blokbay/fossbilling-crypto-payments/releases/latest).
2. Extract it into `library/Payment/Adapter/Blokbay/` of your FOSSBilling installation (the folder must contain `Blokbay.php` and `manifest.json`).
3. In the admin area open **System > Payment gateways > New payment gateway** and install **Blokbay**.

## Configuration

### Connect with Blokbay in one click (recommended)

Open the Blokbay gateway in FOSSBilling (**System > Payment gateways > Blokbay**). At the top of the page:

- **Connect with Blokbay**: sign in to Blokbay (or create your account with an email, Google, Apple or GitHub), confirm the wallet where you want to be paid and you come back to the same page. The secret key, the public key and the webhook signing secret are written into the gateway fields and saved for you, and the webhook URL (`ipn.php?gateway_id=<id>`) is set on your Blokbay account. Nothing to copy.
- **Or start with just a wallet**: enter the wallet address where you want to be paid and your email. Payments work right away; Blokbay creates your account and emails you the link to the dashboard.

How it works: FOSSBilling has no admin action for a payment adapter, so the connection runs in your browser on the gateway page. A random state and a PKCE verifier stay in the session storage of that browser tab; only the SHA-256 of the verifier goes to Blokbay. Blokbay sends you back to the same page with a one-time code (valid 5 minutes), the page checks the state and exchanges the code with `POST /api/v1/connect/token`. Blokbay answers that request only from the exact address (origin) of your FOSSBilling site. The keys are then saved with the normal **Update Gateway** form (your session and CSRF token), and they are never shown on the page. Then enable the gateway and select the accepted currencies.

### Manual setup (advanced settings)

In your Blokbay dashboard, section **Payments from your site**:

1. Copy the secret key (`sk_live_...`) and, optionally, the public key (`pk_live_...`).
2. Set the webhook URL to the callback shown on the gateway page in FOSSBilling, for example `https://billing.example.com/ipn.php?gateway_id=3`.
3. Copy the webhook signing secret (`whsec_...`).

In FOSSBilling, open the Blokbay gateway, paste the keys and the signing secret, enable it, and select the accepted currencies.

Leave "API address" empty: it is only used to test against another server.

## How it works

1. On an unpaid invoice the client chooses Blokbay. The gateway creates a payment with `POST /api/v1/payments` (amount, currency, reference `fossbilling:<site>:<invoice id>`, return and cancel URLs) and sends the client to the Blokbay payment page. A double click or a reload reuses the same payment (Idempotency-Key).
2. The client pays from their wallet.
3. Blokbay sends a signed `payment.paid` webhook to `ipn.php?gateway_id=<id>`. The gateway checks the `Blokbay-Signature` header (`t=<unix>,v1=<HMAC-SHA256 of "<t>.<body>">`, 5 minutes tolerance), reads the payment again with `GET /api/v1/payments/<id>`, checks the reference, currency and amount, adds the funds to the client and pays the invoice. A repeated delivery does not pay twice.
4. The client comes back through `ipn.php` with `?blokbay_payment=<id>`: the same check runs, so the invoice is paid even if the webhook is late, and the client lands on the invoice page.

Errors that should be retried (signature, API not reachable) answer with a 4xx or 5xx status, so Blokbay delivers the webhook again later.

## Development

```
php tests/run.php        # unit tests, no FOSSBilling needed
sh build.sh              # builds dist/blokbay-fossbilling-<version>.zip (manifest.json at the root)
```

The package layout follows the FOSSBilling extension directory rules: `manifest.json` and `icon.png` at the root of the ZIP, gateway class `Payment_Adapter_Blokbay` in `Blokbay.php`.

API reference: https://blokbay.com/docs/api

## License

Apache-2.0. See [LICENSE](LICENSE).
