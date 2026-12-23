# Security and audit

## Secrets

- Credentials come only from environment variables through `config/payments.php`. They are not stored in
  `system_settings` (which only holds the non-secret default provider and on/off switches), not sent to the browser
  (the providers page shows configured/missing, mode, methods and the webhook URL only) and not written to logs, audit
  records or webhook event rows. Tests assert this for Inertia responses, webhook rows, payments, attempts and audit
  logs.
- Gateway logs carry the provider, operation, HTTP status and an error class only; provider messages shown to users
  are sanitised (`AbstractGateway::safeMessage`).
- Live keys are refused outside production; the key prefix must match the configured mode.

## Card and Mobile Money data

The application never collects card numbers, CVVs, PINs or Mobile Money credentials. Customers enter them on the
provider's hosted checkout. Stored payment data is limited to references, amounts, status, method type (card or
mobile money) and dates.

## Trust boundaries

- The browser chooses only a provider and method. Amounts come from the invoice.
- Reaching the return URL proves nothing; only a provider-verified, matching transaction is applied.
- Webhooks are authenticated by signature over the raw body (constant-time comparison, replay window for Paystack)
  and then re-verified with the provider API. CSRF is skipped only for the webhook route, by registering it outside
  the `web` group.
- No route, screen or command can mark a payment as paid without the provider confirming it.

## Authorisation and tenant isolation

- `App\Policies\PaymentPolicy` (invoices, payments, receipts): in a school request only that school's records and
  school permissions count (`subscription.view` to see, `subscription.pay` to pay); on the platform only platform
  billing permissions count (`platform.billing.view`, `platform.billing.manage`, `platform.billing.refund`).
- Route model binding goes through the `BelongsToSchool` scope, so another school's invoice or receipt is a 404.
- Rate limits: checkout 10/min per user, return/refresh 30/min, platform billing actions 30/min, refunds 10/min,
  webhooks 300/min per IP. Provider verification from the browser is additionally limited to once per 10 seconds per
  payment.
- Checkout and refunds use locks (cache lock per invoice, row locks, unique open refund) so concurrent requests cannot
  create duplicate attempts or refunds.

## Audit

| Action | When |
|---|---|
| `subscription.payment_initiated` | Checkout started (payment, attempt, provider, method, amount) |
| `subscription.payment_succeeded` | Verified payment applied |
| `payment.duplicate`, `payment.not_applied` | Payment flagged for review |
| `platform.subscription.payment_confirmed`, `platform.subscription.payment_failed` | Written by Phase 6 when it receives the outcome |
| `platform.payment.verified` | Administrator re-verified a payment |
| `platform.payment.provider_lookup` | Administrator looked a reference up |
| `platform.payment.review_resolved` | Review closed (with note) |
| `platform.payment.webhook_retried` | Event re-queued |
| `platform.payment.refund_requested`, `refund_processed`, `refund_failed` | Refunds |
| `platform.payments.providers_configured` | Provider settings changed |

## Notifications

Sent after the transaction commits, only for events that happened: payment received (school and platform), payment
failed (school and platform; renewals use the Phase 6 "renewal payment failed" notice instead), payment needs review,
duplicate, reversed, refund processed/failed (platform), invoice overdue (school and platform). School notices go to
active members with `subscription.view`; platform notices to users with `platform.notifications.view` (category
"Failed payments").
