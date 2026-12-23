# Provider setup

Nothing below has been done for this project yet; it is the checklist for when the business is ready.

## Paystack (primary)

1. Create a Paystack business account for the Ghana entity and complete compliance (KYC): business registration,
   director identification, settlement bank or Mobile Money account. Live mode is unlocked only after approval.
2. In **Settings → API Keys & Webhooks**, copy the **test** secret key (`sk_test_…`) and public key (`pk_test_…`).
3. Set the webhook URL to `https://<platform host>/webhooks/payments/paystack` and create a **webhook signing
   secret** (`whsec_…`). Without one, Paystack only sends the legacy `X-Paystack-Signature`; set
   `PAYSTACK_LEGACY_WEBHOOK_SIGNATURE=true` only in that case.
4. Make sure the channels you offer (`card`, `mobile_money`) are enabled for GHS on the account and match
   `PAYSTACK_CHANNELS_GHS`.

## Flutterwave (alternative)

1. Create a Flutterwave business account and complete compliance for Ghana.
2. In **Settings → API keys**, copy the **test** secret key (`FLWSECK_TEST-…`) and public key.
3. In **Settings → Webhooks**, set the URL to `https://<platform host>/webhooks/payments/flutterwave` and choose a
   long random **secret hash**; put the same value in `FLUTTERWAVE_SECRET_HASH`.
4. Enable Ghana Mobile Money and cards on the account (`FLUTTERWAVE_CHANNELS_GHS`).

## Environment

```
PAYMENTS_DEFAULT_PROVIDER=paystack
PAYSTACK_MODE=test
PAYSTACK_PUBLIC_KEY=pk_test_…
PAYSTACK_SECRET_KEY=sk_test_…
PAYSTACK_WEBHOOK_SECRET=whsec_…
FLUTTERWAVE_MODE=test
FLUTTERWAVE_PUBLIC_KEY=FLWPUBK_TEST-…
FLUTTERWAVE_SECRET_KEY=FLWSECK_TEST-…
FLUTTERWAVE_SECRET_HASH=<random string>
PAYMENTS_ISSUER_NAME=… PAYMENTS_ISSUER_ADDRESS=… PAYMENTS_ISSUER_EMAIL=… PAYMENTS_ISSUER_TAX_ID=…
```

All variables are listed (empty) in `.env.example`. Keys live in the environment only: never in the database, the
repository, Inertia props, API responses or logs. Test and live keys are separate variables only in the sense that
you swap them per environment; the mode must match the key prefix, and **live keys are refused unless
`APP_ENV=production`** (`AbstractGateway::configurationProblems`). After changing `.env`, run
`php artisan config:clear` (or `config:cache` in production). **Billing → Providers** then shows each provider as
configured or lists what is missing, without showing any key.

## Sandbox test plan (not yet carried out)

Requires test keys and a public HTTPS URL for webhooks (for example a tunnel to the development machine).

1. Configure a plan price, create a subscription request for a test school, open **Billing**, pay with Paystack using
   a Paystack test card and with test Mobile Money; confirm the return page first shows "waiting" then the result,
   the subscription activates once, an invoice is paid and a receipt issued.
2. Confirm the webhook arrives (**Reconciliation** shows no failed events; the payment page lists the event as
   processed). Re-send it from the dashboard: nothing changes.
3. Abandon a checkout; after 30 minutes `payments:process` expires it and a new attempt can start.
4. Repeat with Flutterwave (test card, `mobilemoneyghana`).
5. Refund part of a payment, then the rest, and confirm refund webhooks update the refund.
6. Rotate the Paystack webhook secret and confirm deliveries still verify.
7. Record the results in [verification-status.md](verification-status.md).
