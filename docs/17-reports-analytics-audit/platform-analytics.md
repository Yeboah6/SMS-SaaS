# Platform analytics

`/platform/analytics` (`platform.analytics.view`). Seventeen reports in five categories, all from the platform's own
tables. Revenue reports also need `platform.billing.view`; the SMS report also needs `platform.sms.view`.

| Category | Reports |
|---|---|
| Schools | Schools by status (account status and subscription status, separately); registrations and growth per month; onboarding completion by status and source |
| Subscriptions | Subscriptions by plan and status; movements per month (activations, renewals, reactivations, upgrades, downgrades, cancellations, expiries, from `subscription_events`); capacity utilisation per school (paged) |
| SaaS revenue | MRR and ARR; collections; revenue by plan and billing frequency; outstanding invoices (paged); refunds; payment gateway activity |
| Usage | Usage by school (paged, counts only); add-ons; SMS usage; notifications |
| Activity | Sign-ins, recorded actions and active schools per month |

## MRR and ARR

**MRR (monthly recurring revenue)**, per currency:

1. Take every subscription that is **running and paid for**: status `active`, `past_due` or `grace_period`.
   Trials, pending payment, expired, cancelled and suspended subscriptions add nothing.
2. Its **agreed price for the current billing period**: `school_subscriptions.price_amount`, written by the
   subscription engine when a payment is confirmed (the plan price only; add-ons are separate).
3. Plus its **active recurring add-ons** (student capacity, storage): `unit_price × quantity` per billing period. An
   add-on awaiting payment, without a price, or in another currency is not added.
4. Divided by the number of months in the billing period: monthly 1, termly `subscriptions.billing.termly_months`,
   annual 12. (An add-on uses its own billing frequency, otherwise the subscription's.)
5. A running subscription **without an agreed price** (no `price_amount` or no billing frequency) is counted as
   *unpriced* and left out. **Nothing is estimated** from catalogue prices, and unset prices never produce revenue.

**ARR = MRR × 12**: the current annual run-rate. It is **not** last year's collections and not historical payments ×
12.

**At risk** = the MRR of subscriptions that are past due or in grace.

Amounts are added with `brick/math` decimals (six decimal places during division, rounded half-up to two at the end).
Currencies are never added together or converted.

## Collections

From the `payments` table (one row per payment, whatever the number of webhook deliveries):

- **Counted:** payments that were confirmed (`successful`, `partially_refunded`, `refunded`), in the month they were
  paid (`paid_at`).
- **Never counted:** `failed`, `cancelled`, `expired`, `pending`, `processing` payments. Failed, cancelled and expired
  payments are shown as a separate count.
- **Refunds** are deducted in the month the provider **processed** them (`refunds.status = processed`, by
  `processed_at`). Refunds that are pending, processing or failed are not deducted.
- **Split by purpose:** subscriptions (initial subscription, reactivation, renewal, upgrade), recurring add-ons
  (student capacity, storage), one-time add-ons and services (SMS top-ups, training, onboarding, other add-ons). A
  renewal payment also pays for the recurring add-ons it renews and is counted under subscriptions.
- **School fees** (Phase 11 `fee_payments`) are never read. A test checks that no revenue query touches any `fee_`
  table or `students`.
- Webhook deliveries (`payment_webhook_events`) are only shown in the gateway report as deliveries received, never as
  money.

**Revenue by plan and billing frequency** uses the plan and frequency the payment was for (recorded on its billing
request), not the school's plan today. Payments without a billing request are shown as "Plan not recorded".

**Outstanding invoices**: SaaS invoices issued, pending or overdue, with the balance per currency.

## Usage and drill-down

Usage reports are **counts only**: active students, employed staff, active accounts, storage used and the school's
storage (or "Not configured"), SMS sent in 30 days, SMS credits, active add-ons. No student, staff, guardian, file or
message detail is listed. The only drill-down is a link to the existing platform school page
(`/platform/schools/{public_id}`), which needs `platform.schools.view` and records its own access as before. Platform
analytics never switch into a school's context and never read a school's records row by row.

## The platform dashboard

The two Phase 4 placeholders ("Revenue overview" and "Active students", previously "not available yet") now show:

- **Recurring revenue**: MRR, ARR, subscriptions counted and the number left out for having no agreed price, only for
  users with `platform.billing.view` (others see that the figures need billing access);
- **Active students**: students with an active enrolment across schools, and how many schools have them.
