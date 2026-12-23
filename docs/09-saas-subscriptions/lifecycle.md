# Subscription lifecycle

One subscription row per school (`school_subscriptions.school_id` is unique). It moves between states; it is never deleted, and ending a subscription never deletes or deactivates school data.

## States

| State | Meaning | Paid features |
|---|---|---|
| `trial` | Free trial running | Yes, until `trial_ends_at` |
| `pending_payment` | A paid plan was chosen; the first payment has not been confirmed | No |
| `active` | Paid and within the current period | Yes, until `current_period_end` |
| `past_due` | A renewal payment failed while paid time remains | Yes, until `current_period_end` |
| `grace_period` | The period ended without payment; 7 days to pay | Yes, until `grace_ends_at` |
| `expired` | Trial or grace period ended unpaid | No |
| `cancelled` | Ended at the school's or platform's request | No |
| `suspended` | Suspended by the platform (`status_before_suspension` kept) | No |

Allowed transitions are declared in `SubscriptionStatus::transitions()` and enforced by `SubscriptionEngine::transition()`; an illegal transition throws. Access also checks time (`EntitlementService::grantsAccess`), so an overdue trial or grace period stops granting access even before the scheduled job has run.

```
trial ──paid conversion──▶ pending_payment ──payment confirmed──▶ active
  │                                                          │   ▲
  └─ trial ends unpaid ─▶ expired ◀── grace ends unpaid ──┐   │   │ renewal paid
                                                         │   ▼   │
                            active ── renewal fails ──▶ past_due ┤
                            active/past_due ── period ends unpaid ──▶ grace_period
any live state ──platform──▶ suspended ──lift──▶ previous state
trial/pending/active/past_due/grace ──cancel──▶ cancelled (paid time: at period end)
expired/cancelled ──subscribe + payment confirmed──▶ active (reactivation)
```

## Trial

- 14 days (`subscriptions.trial.days`), on any active plan. Custom-capacity (Enterprise) plans can only be arranged by the platform, which sets the custom capacity at the same time.
- **One trial per school, ever.** The trial dates live on the school's single subscription row, which is never deleted, and the service refuses a second trial (`hasUsedTrial()`), under a row lock so two concurrent requests cannot both start one.
- No payment details are needed. Full access to the chosen plan's features and capacity.
- Upgrading during a trial switches the plan immediately at no cost; the end date does not move.
- Converting to paid creates a `new_subscription` payment request; the trial keeps running until its end date or until payment is confirmed, whichever is first. The first paid period starts when payment is confirmed.
- Reminder 3 days before the end (`trial.reminder_days`), sent once (idempotency key). When it ends unpaid the subscription becomes `expired`.
- The SMS allowance during a trial is controlled by `subscriptions.sms.allowance_during_trial` (default true).

## Paid subscription and renewal

1. `subscribe()` (school or platform) → `pending_payment` (or stays `trial` when converting) + billing action `new_subscription` for the configured price. The amount always comes from the server's price table.
2. Payment confirmed (`PaymentOutcomeReceiver::paymentSucceeded`) → `active`, period starts now, a `subscription_periods` row is written, plan snapshot taken, SMS allowance allocated if a term is running.
3. Seven days before `current_period_end`, the processor raises a `renewal` billing action (amount = plan price + recurring add-ons, or the next plan if a downgrade is scheduled and fits).
4. Renewal paid before the period ends → the new period starts exactly at the old period end (no gap, no overlap).
5. Renewal payment **fails** while paid time remains → `past_due`; access continues to the period end; the school can still pay.
6. Period ends unpaid → `grace_period`, `grace_ends_at` = period end + 7 days (`subscriptions.grace.days`). Set once, never extended by further failures. Reminder 2 days before it ends.
7. Paid during grace → `active`; the new period starts at the **original** period end, so grace days are not free extra time.
8. Grace ends unpaid → `expired`, open plan changes cancelled, recurring add-ons expired, pending requests cancelled.

Payment requests for new subscriptions, renewals and reactivations stay open until paid or cancelled (choosing a different plan, cancelling the subscription or expiry cancels them). Upgrade and recurring add-on quotes are priced for the rest of the current period, so they carry `expires_at` = period end and the processor cancels them when it passes; a late payment for an expired quote is rejected. Payments are matched to requests by reference, amount and currency (see [payment-integration-contract.md](payment-integration-contract.md)).

## Cancellation

- With paid time remaining (`active`, `past_due`): `cancel_at_period_end = true`, the pending renewal is cancelled, access continues to the period end, then `cancelled`. Open plan changes are withdrawn.
- `trial`, `pending_payment`, `grace_period`: cancelled immediately.
- A reason (5–500 characters) is required and recorded.
- No refunds are calculated in Phase 6.

## Suspension

Platform only (`administer`). Records the reason and the previous status; access stops immediately; billing dates do not change. Lifting the suspension restores the previous status; if its paid time ran out meanwhile, the next scheduled run moves it on (grace period or expiry). School *account* suspension (Phase 5) is a separate concept and is not changed by this.

## Reactivation

From `expired` or `cancelled`, a new paid subscription request creates a `reactivation` billing action on the same row. The subscription becomes `active` only when payment is confirmed. A new trial is never granted.

## History

Every change writes an append-only `subscription_events` row (type, from/to status, plan, actor, data, `occurred_at`); updates and deletes are blocked by the model. Events that must happen once (reminders, allocations, payment outcomes) carry a unique `idempotency_key`.
