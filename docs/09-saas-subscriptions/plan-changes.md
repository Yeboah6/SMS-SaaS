# Plan changes

At most one open change per subscription (a generated column makes a second open change impossible at database level). "Higher" and "lower" are decided by the plans' display order (`sort_order`), never by name.

## Upgrades — immediate, prorated

- Available on `trial` and `active` subscriptions not set to cancel.
- **During a trial**: applied immediately, free, trial end date unchanged.
- **Paid**: the service calculates `(new period price − current period price) × remaining fraction` for the subscription's billing frequency (see [commercial-model.md](commercial-model.md#rounding-rules)), records a `subscription_changes` row (`pending_payment`, with the calculation inputs) and an `upgrade` billing action that expires at the end of the current period.
- **The plan does not change before payment is confirmed.** On a verified payment the upgrade is applied at once: new plan, new snapshot, higher capacity and features immediately; the period dates do not move; the pending renewal (if raised) is re-quoted at the new plan's price.
- If the difference is zero (equal prices) the upgrade is applied straight away without a payment request.
- If the target plan has no price at the subscription's frequency, the upgrade is refused.
- Withdrawing the change cancels its payment request.

## Downgrades — next renewal, capacity-checked

- Only on `active` subscriptions; never to a custom-capacity plan (arranged by the platform).
- Recorded as a `scheduled` change effective at `current_period_end`. No charge and no refund.
- When the renewal is raised (7 days before the end) the engine checks that the school's **active students fit the lower plan's capacity** (plan capacity + recurring capacity add-ons):
  - fits → the renewal is priced at the lower plan and the change is applied when the next period starts;
  - does not fit → the downgrade is **blocked**: the change is cancelled with a reason, a `downgrade_blocked` event and a notification are recorded, and the current plan renews.
- **No enrolment is ever deleted, deactivated or changed by a downgrade.** Since Phase 9 the active count is real (`ActiveStudentCounter`), so a downgrade that would leave more active students than the lower plan permits is blocked.
- Scheduling or withdrawing a downgrade re-quotes a pending renewal.
