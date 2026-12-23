# Refunds and reconciliation

## Refunds (`platform.billing.refund`)

From a payment's page on **Billing → Transactions**:

- Full or partial, sent to the provider that took the payment: Paystack `POST /refund` (transaction id, amount in
  pesewas), Flutterwave `POST /v3/transactions/{id}/refund` (needs the transaction id).
- The amount must be positive and at most the refundable balance (amount paid minus processed refunds). Only one
  refund per payment can be open at a time (`refunds.open_payment_id` is unique), so two refunds can never race.
- A refund counts only once the provider reports it **processed** (immediately, through `refund.*` webhooks, "Check
  status", or `payments:process`). Then the payment's `refunded_amount` grows and its status becomes
  `partially_refunded` or `refunded`.
- Provider refusal → refund `failed` with the reason. Timeout → `processing` until confirmed (no second refund can be
  started meanwhile).
- **Refunds never change entitlements.** The subscription, capacity, SMS credits and storage stay as they are; the
  billing team decides separately (for example by cancelling the subscription in Phase 6 screens).
- Audited: `platform.payment.refund_requested`, `refund_processed`, `refund_failed`.

## Reviews

A payment is flagged `review` (with a reason) when money was received but could not be applied automatically:
amount, currency or reference mismatch; duplicate payment; paid but the request was cancelled or the quote expired;
reversal by the provider. Flagged payments are listed first on **Reconciliation**. After dealing with it (usually a
refund) a billing manager closes the review with a note (`platform.payment.review_resolved`). Closing a review
never changes the payment, invoice or subscription.

## Reconciliation screen (`platform.billing.view`; actions need `platform.billing.manage`)

- **Look up a provider transaction**: read-only comparison of the provider's record for a reference with ours
  (status, amount, currency), including references we do not know (unmatched).
- Lists: needs review, waiting on the provider beyond the pending window, paid more than once, failed/expired/reversed
  in the last 30 days, webhook events that failed, were unmatched or were rejected, open refunds.
- **Verify with provider** (on a payment): runs the normal verification. If the provider confirms a matching success,
  it is applied exactly as a webhook would. There is **no way to mark a payment as paid by hand**.
- **Process again** (on a verified event that failed or was unmatched).

The screens show only recorded data. Nothing is generated to populate them.

## Scheduled processing

`payments:process` runs every 15 minutes (`routes/console.php`, `withoutOverlapping`, `onOneServer`) and can be run by
hand; `--only=attempts|invoices|refunds` runs single tasks. It is idempotent:

- re-verifies attempts still open after 5 minutes (at most every 10 minutes each, 100 per run): catches missed
  webhooks and expires abandoned checkouts;
- marks issued invoices past their due date as overdue and notifies the school once;
- refreshes open refunds that have a provider reference.
