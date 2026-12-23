# Payment integration contract (for Phase 7)

> **Implemented in Phase 7.** The payment layer described in [docs/10-payment-and-billing](../10-payment-and-billing/README.md) calls this contract; the text below is kept as the Phase 6 specification it was built against.

Phase 6 contains **no payment gateway code**: no Paystack or Flutterwave SDK, checkout session, card or Mobile Money handling, webhook route, gateway credential, or simulated success. This is the boundary Phase 7 must connect to.

## What Phase 6 produces: billing actions

`subscription_billing_actions` is the list of amounts the platform is waiting for:

| Column | Meaning |
|---|---|
| `reference` | Unique, unguessable reference to send to the provider and match on return |
| `type` | `new_subscription`, `renewal`, `upgrade`, `addon_purchase`, `reactivation` |
| `status` | `pending`, `paid`, `cancelled` |
| `amount`, `currency` | Calculated by the server; the only amount that may be charged |
| `due_at`, `expires_at` | Due date; quotes (upgrade, prorated add-on) expire at the period end |
| `payload` | What to apply when paid (plan, change, add-on, period) |
| `payment_provider`, `payment_reference` (unique) | Filled when a verified payment is applied |
| `failure_count`, `last_failed_at`, `last_failure_reason` | Failed attempts reported by the provider |

Phase 7 should create its own `payments` / `invoices` records that point at a billing action by reference, and must never create or change subscription state directly.

## What Phase 7 must call: `PaymentOutcomeReceiver`

```php
interface PaymentOutcomeReceiver
{
    public function paymentSucceeded(VerifiedPayment $payment): SubscriptionBillingAction;
    public function paymentFailed(FailedPayment $payment): SubscriptionBillingAction;
}
```

Bound to `PaymentOutcomeHandler`. Call it only **after** the provider has verified the transaction server-side (webhook signature checked *and* transaction re-verified via the provider API).

- `VerifiedPayment(billingActionReference, provider, providerReference, Money amount, paidAt)`
- `FailedPayment(billingActionReference, provider, providerEventId, reason, failedAt)`

The handler, inside a locked transaction:

1. Finds the billing action by reference (unknown → `PaymentOutcomeRejected::unknown`).
2. Rejects payments for cancelled or expired requests (`notPayable`) and any amount or currency that differs from the request (`amountMismatch`) — an over- or under-payment is never applied automatically.
3. Is **idempotent**: the same provider reference for an already-paid action returns it unchanged; a different provider reference for a paid action, or a provider reference already used for another action, is rejected (`alreadyPaid`).
4. Marks the action `paid` and applies it: activation, renewal (new period from the old period end), reactivation, upgrade, or add-on activation.
5. Failed outcomes are de-duplicated by `provider` + `providerEventId`; a renewal failure makes the subscription `past_due` (paid time left) or starts the grace period.

Phase 7 must handle `PaymentOutcomeRejected` (log, alert, reconcile/refund) rather than retrying blindly.

## Not to do in Phase 7

- Do not trust amounts, plans or statuses from the browser or from redirect query strings; use the billing action.
- Do not mark a billing action paid from an admin screen without provider verification.
- Do not bypass the handler by updating `school_subscriptions` directly.
