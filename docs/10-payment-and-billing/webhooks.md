# Webhooks

Endpoint: `POST /webhooks/payments/{provider}` (`paystack`, `flutterwave`). Register the full URL shown on
**Billing → Providers** in each provider dashboard.

The route is registered outside the `web` middleware group, so it has no session, no CSRF token and no tenant
resolution. It is rate limited per IP (`payment-webhooks`, 300/min); the limit only stops floods and is not a
substitute for signature checks. IP allowlisting is not used for authentication.

## Processing steps (`WebhookProcessingService::receive`)

1. Unknown provider → 404. Provider not configured → 503 (nothing stored).
2. **Signature check on the raw body**, before parsing:
   - **Paystack (current scheme)**: header `Paystack-Signature: t=<unix time>,v1=<key id>:<hex>` (several `v1`
     values may appear while a secret is rotated). Expected value: HMAC-SHA512 of `"{t}.{raw body}"` keyed with the
     webhook signing secret (`PAYSTACK_WEBHOOK_SECRET`, `whsec_…`), compared with `hash_equals`. The timestamp must
     be within `PAYSTACK_SIGNATURE_TOLERANCE` seconds (default 300) to stop replays. Paystack does not document a
     tolerance; 300 seconds is our choice.
   - **Paystack (legacy)**: `X-Paystack-Signature`, HMAC-SHA512 of the raw body keyed with the secret key. Accepted
     **only** when `PAYSTACK_LEGACY_WEBHOOK_SIGNATURE=true`, for an account without a signing secret yet.
   - **Flutterwave**: header `verif-hash` must equal the secret hash set in the dashboard (`FLUTTERWAVE_SECRET_HASH`),
     compared with `hash_equals`.
   - Invalid or missing → 401; a `rejected` event row is stored (keyed by a hash of the body) without the payload or
     signature.
3. Parse. A signed but malformed body → 400 (stored as rejected).
4. De-duplicate on `(provider, dedupe_key)`: Paystack sends no event id, so the key is a SHA-256 of the signed body
   (retries carry the same body); Flutterwave uses `{event}:{data.id}:{status}`. A repeat is acknowledged with 200 and
   not processed again (unless the earlier one failed or was unmatched).
5. Store normalised fields only (provider, event type, reference, transaction id, provider status, currency, amount,
   method) and return 200 quickly. Processing happens in `ProcessPaymentWebhook` on the queue (5 tries, back-off
   1, 5, 15, 30 minutes).

## Processing the event

- Charge events: find the attempt by reference (or transaction id), then **re-verify with the provider API**
  (`PaymentVerificationService`). The event body itself never changes a payment, so a forged, replayed or
  out-of-order event cannot do anything on its own. A Flutterwave transaction id from the event is only used as a
  lookup hint: the verified transaction must carry our reference.
- Refund events: find the refund by provider refund id and refresh it from the provider.
- No matching attempt or refund → `unmatched` (visible on Reconciliation, can be processed again).
- Other events → `ignored`.

Flutterwave expects a 200 within 60 seconds and retries 3 times, 30 minutes apart; Paystack also retries failed
deliveries. Missed deliveries are covered by `payments:process`, which re-verifies open attempts every 15 minutes.

## Queue

In production run a queue worker (`php artisan queue:work`) so webhooks are processed promptly. With
`QUEUE_CONNECTION=sync` (tests) processing runs inside the request.

## School-fee checkouts (Phase 11)

School-fee checkouts use the same endpoint (`/webhooks/payments/{provider}`), the same signature check and the same
`payment_webhook_events` de-duplication. Only the matching step differs: when a charge event matches no SaaS
`payment_attempts` row and its reference starts with `FEE-`, `WebhookProcessingService::schoolFeeCheckout()` looks up
the `fee_checkouts` row for that provider and reference, switches to that school's context (`SchoolContext::runAs`)
and calls `FeeCheckoutService::verify()`. That service asks the provider for the transaction again; the webhook body
is never trusted for the amount or status.

- The checkout row is locked (`lockForUpdate`) and a checkout that already has a payment is left alone, so a repeated
  webhook, the return page and the scheduled check together record **one** payment.
- A paid amount or currency that differs from the checkout, a transaction carrying another reference, or balances
  that changed since the checkout started put the checkout in **review** (audited, no payment recorded).
- `php artisan school-fees:process` (scheduled every 15 minutes in `routes/console.php`) re-verifies checkouts that are
  still open after 10 minutes, at most once every 30 minutes each, in case a webhook never arrives.
- Nothing on this path touches `payment_attempts`, `payments`, `invoices`, `receipts`, subscriptions or SMS wallets.

Like the SaaS path, this is tested with faked provider APIs only. No real webhook has been delivered.

