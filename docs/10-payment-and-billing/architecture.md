# Architecture

## Connection to Phase 6

Phase 6 creates **billing actions** (payment requests) and exposes one entry point for outcomes,
`App\Contracts\Subscriptions\PaymentOutcomeReceiver`. Phase 7 does not add a second activation engine: once a payment
is verified it calls `paymentSucceeded(VerifiedPayment)` (or `paymentFailed(FailedPayment)`), and the subscription
engine activates, renews, upgrades or activates add-ons exactly as before. The `providerReference` passed is the
attempt reference, which Phase 6 stores in `subscription_billing_actions.payment_reference` (unique), so the same
provider transaction can never be applied twice. A monthly renewal therefore never allocates the termly SMS
allowance: that stays with the Phase 6 term logic.

```
billing action (Phase 6) ──observer──▶ invoice ──1:1──▶ payment ──1:n──▶ payment attempts ──▶ provider
                                                         │                     ▲
                                                         ├──▶ receipt          │ verify (API)
                                                         └──▶ refunds          │
                       PaymentOutcomeReceiver ◀── fulfilment ◀── verification ◀┴── return page / webhook / scheduler / admin
```

## Tables (migration `2026_12_23_000001_create_payment_tables`)

| Table | Purpose |
|---|---|
| `invoices` | One per billing action (`subscription_billing_action_id` unique). Number `INV-YYYYMM-…`, purpose, amount, status (issued, pending, paid, overdue, cancelled), due date, JSON snapshot of issuer, school and items. |
| `payments` | One per invoice: the obligation being paid. Reference `PAY-…`, purpose, amount, refunded amount, normalised status, provider, method, provider reference and transaction id (unique per provider), review flag, timestamps. |
| `payment_attempts` | One per checkout started with a provider. Reference `{payment}-{n}` is what the provider sees (Paystack `reference`, Flutterwave `tx_ref`). Status: initializing, pending, successful, failed, expired, unknown. |
| `receipts` | One per confirmed payment (`payment_id` unique), immutable once written. |
| `refunds` | Requested refunds. `open_payment_id` (unique, cleared when final) allows only one open refund per payment. |
| `payment_webhook_events` | Platform-owned record of received webhooks: normalised fields only, unique per `(provider, dedupe_key)`. |

All school-owned tables use `BelongsToSchool` and composite foreign keys `(x_id, school_id)`, like the rest of the
schema. Foreign keys restrict deletes: billing history is never cascaded away.

### Payment statuses

`pending`, `processing`, `successful`, `failed`, `cancelled`, `expired`, `reversed`, `partially_refunded`, `refunded`
(`App\Enums\Payments\PaymentStatus`). Provider statuses are mapped in each gateway:

| Paystack | Flutterwave | Normalised |
|---|---|---|
| `success` | `successful` | successful |
| `failed` | `failed` | failed |
| `abandoned` | `pending` | pending |
| `ongoing`, `pending`, `processing`, `queued` | — | processing |
| `reversed` | — | reversed |
| — | `cancelled` | cancelled |

Purposes (`PaymentPurpose`): initial subscription, reactivation, renewal, upgrade, student capacity, SMS top-up,
storage, training, onboarding (and "add-ons" for a mixed request).

## Services (`app/Services/Payments`)

| Class | Responsibility |
|---|---|
| `Gateways\PaystackGateway`, `Gateways\FlutterwaveGateway` | Implement `App\Contracts\Payments\PaymentGateway`: initialize, verify, webhook signature, parse, refund, refund status. Shared HTTP handling in `AbstractGateway` (timeouts, error classification, no secrets in logs). |
| `PaymentGatewayManager` | Resolves gateways, decides which are available (configured, enabled, supports the currency), default first. |
| `PaymentSettings` | Non-secret choices stored in `system_settings` (`payments.*`): default provider, provider choice, provider on/off. |
| `PaymentReferenceGenerator` | Unique payment, attempt, invoice, receipt and refund references. |
| `InvoiceService` (+ `App\Observers\BillingActionObserver`) | Issues the invoice when a billing action is created, cancels it when the action is cancelled, marks pending/paid/overdue. |
| `PaymentService` | Checkout: authorisation, locking, failover rules, attempt creation, gateway initialisation. |
| `PaymentVerificationService` | Asks the provider, compares reference/amount/currency/metadata, records the result. The only path to success. |
| `PaymentFulfilmentService` | Applies a verified success once: payment, `PaymentOutcomeReceiver`, invoice, receipt, audit, notifications. Flags duplicates and "paid but not applied" for review. |
| `WebhookProcessingService` (+ `App\Jobs\Payments\ProcessPaymentWebhook`) | Receives, authenticates, de-duplicates, stores and queues webhooks; processing re-verifies through `PaymentVerificationService`. |
| `RefundService` | Full and partial refunds through the original provider. |
| `ReconciliationService` | Manual re-verification, provider lookup, closing reviews, re-processing events. |
| `PaymentProcessor` (`payments:process`) | Scheduled re-checks of open attempts, overdue invoices, open refunds. |
| `BillingDocuments` (+ `App\Support\Pdf\SimplePdf`) | Invoice and receipt PDFs from snapshots. |
| `BillingPresenter`, `PaymentNotifier` | Page payloads (no secrets) and notifications. |

## Routes

School host (`/school/billing`, middleware `can:subscription.view`; paying needs `subscription.pay`):

| Method | Path | Purpose |
|---|---|---|
| GET | `/school/billing` | Amount due, invoices, payments, receipts, renewal |
| GET | `/school/billing/invoices/{invoice}` | Invoice, provider and method choice, attempts |
| POST | `/school/billing/invoices/{invoice}/pay` | Start or continue checkout (throttled 10/min per user) |
| GET | `/school/billing/payments/{payment}` | Payment status |
| GET | `/school/billing/payments/{payment}/return` | Provider return URL: verifies server-side, shows the result |
| POST | `/school/billing/payments/{payment}/refresh` | "Check status" |
| GET | `/school/billing/invoices/{invoice}/pdf`, `/school/billing/receipts/{receipt}/pdf` | Documents |

Platform host (`/platform/billing`): overview, payments (list, show, verify, resolve, refund), invoices, refunds
(list, refresh), reconciliation (lists, lookup, event retry), providers (status, settings), invoice and receipt PDFs.
Viewing needs `platform.billing.view`; verify, resolve, lookup, retry and provider settings need
`platform.billing.manage`; refunds need `platform.billing.refund`.

Webhooks: `POST /webhooks/payments/{provider}`, registered **outside** the `web` group (no session, CSRF or tenant
resolution), rate limited per IP.

## Permissions added

| Permission | Granted to |
|---|---|
| `subscription.pay` (school) | Proprietor, Headteacher (all school permissions), Accountant, Bursar |
| `platform.billing.view` | Super Admin, SaaS Administrator, Billing Administrator |
| `platform.billing.refund` | Super Admin, Billing Administrator |

`platform.billing.manage` already existed (Billing Administrator, Super Admin). Run `php artisan access:sync` after
deploying.

## Screens

School: **Administration → Billing** (`school/billing/index`, `invoice`, `payment`), plus a link from the
subscription page when payment requests are waiting. Platform: **Billing and payments** (`platform/billing/index`,
`payments`, `payment`, `invoices`, `refunds`, `reconciliation`, `providers`).
