# Checkout, verification and fulfilment

## Starting a payment

1. A school user with `subscription.pay` opens an invoice on **Billing** and chooses a provider (and optionally a
   method: card or Mobile Money). Only providers that are configured, switched on and support the invoice currency are
   offered; without provider choice only the default is shown.
2. `POST /school/billing/invoices/{invoice}/pay` sends `provider` and `method` only. Any `amount` or `currency` in the
   request is ignored: the amount is the invoice's, which is the Phase 6 billing action's amount, computed from
   configured prices.
3. `PaymentService::checkout` authorises (`pay` on the invoice: school context, same school, `subscription.pay`),
   takes a cache lock per invoice, checks the invoice and billing action are still payable (not paid, cancelled or an
   expired quote, amount positive and equal to the action), and finds or creates the invoice's payment.
4. Every attempt that might still change is verified with its provider first (see failover below).
5. A new attempt is created (`initializing`) with reference `{payment reference}-{n}`, then the gateway is called:
   - **Paystack** `POST /transaction/initialize` with email, amount in pesewas (`minor()`, exact decimal maths),
     currency, reference, `callback_url`, `channels` (`card`, `mobile_money`) and metadata (payment reference,
     invoice number, school code, purpose, `cancel_action`). The response's `authorization_url` must be https.
   - **Flutterwave** `POST /v3/payments` with `tx_ref`, amount as a decimal string, currency, `redirect_url`,
     `payment_options` (`card`, `mobilemoneyghana`), customer, `meta` and customizations. The response's `data.link`
     must be https.
6. On success the attempt becomes `pending`, the invoice `pending`, the action is audited
   (`subscription.payment_initiated`), and the browser is sent to the provider (`Inertia::location`).

## Failover rules

| Situation | What happens |
|---|---|
| Provider unreachable before initialisation (DNS/connection failure) | Attempt `failed`; "could not be reached, try again or choose another provider". Another provider may be used straight away. |
| Initialisation definitively refused (4xx, `status: false`) | Attempt `failed` with the provider's message; a new attempt may start. |
| Timeout or 5xx during initialisation | Attempt `unknown`: the provider may have created the transaction. No new attempt until it is verified. |
| A checkout is `pending` | Same provider: the existing checkout URL is reused (no new transaction). Another provider: refused until the first one is final. |
| `unknown` attempt, provider still unreachable | Refused: "still confirming the previous attempt". |
| `unknown` attempt, provider has no record | Attempt `failed` (the link never reached the customer); a new attempt may start. |
| Confirmed failed, cancelled or expired | A new attempt with any available provider may start. |

## Returning from the provider

The provider sends the customer to `/school/billing/payments/{payment}/return`. **The query string is ignored and
nothing is marked paid because the customer arrived.** The controller verifies the payment's attempts with the
provider API (at most once every 10 seconds per payment) and shows what the provider confirmed: a pending notice
("waiting for the provider to confirm"), the confirmation, or the failure. "Check status" repeats the verification.

## Verification (`PaymentVerificationService`)

Run from the return page, the webhook job, the scheduler (`payments:process`), checkout (for open attempts) and the
platform "Verify with provider" button. For each attempt it calls:

- Paystack `GET /transaction/verify/{reference}`;
- Flutterwave `GET /v3/transactions/{id}/verify` when the numeric transaction id is known, otherwise
  `GET /v3/transactions/verify_by_reference?tx_ref=`.

A provider **success** is applied only if the provider's reference equals the attempt reference, the currency and
amount equal the payment's exactly, and any `payment_reference` metadata belongs to this payment. A mismatch marks the
attempt successful (money was taken) but puts the payment **under review** with the reason; nothing is fulfilled.

| Provider result | Effect |
|---|---|
| success, matching | Fulfilment (below) |
| success, mismatch | Review, no fulfilment, platform notified |
| failed / cancelled | Attempt failed. When no attempt is open the payment becomes `failed`, the invoice returns to issued/overdue, Phase 6 `paymentFailed` is called (renewals go past due there) and the school is told. A confirmed success is never downgraded by a later answer. |
| abandoned / pending | Stays pending; after `PAYMENTS_PENDING_ATTEMPT_MINUTES` (30) it is expired so a new attempt can start |
| processing (e.g. Mobile Money approval) | Stays open, payment `processing` |
| reversed | A paid payment becomes `reversed` and goes to review (entitlements are not reversed automatically) |
| not found | Unknown/initialising attempt: failed. Pending attempt: expired after the pending window (Flutterwave only creates a transaction when the customer pays). |
| provider error | Nothing changes; checked again later |

## Fulfilment (`PaymentFulfilmentService`)

Under a row lock on the payment and attempt:

- payment already paid with this attempt: nothing to do (idempotent re-delivery);
- payment already paid with **another** attempt: the attempt is recorded as successful and the payment is flagged
  "Duplicate payment … Refund one of them". Nothing is applied twice;
- otherwise the payment becomes `successful`, then `PaymentOutcomeReceiver::paymentSucceeded` applies it to the
  subscription. If Phase 6 refuses (`PaymentOutcomeRejected`: the request was cancelled, the quote expired, already
  paid), the payment stays successful but is flagged "Paid but not applied" for review and refund;
- if applied: `fulfilled_at` is set and the invoice is marked paid;
- a receipt is issued for every confirmed payment (unique per payment).

Audit (`subscription.payment_succeeded`, `payment.duplicate`, `payment.not_applied`) and notifications are written
after the transaction commits.

Because the attempt reference is passed to Phase 6 as the provider reference, and `payment_reference` is unique on
billing actions, the same transaction can never extend a subscription, add capacity, allocate SMS credits or activate
storage twice, whichever path (return page, webhook, scheduler, administrator) confirms it first.
