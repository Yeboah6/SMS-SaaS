# Capacity, add-ons and the SMS wallet

## Student capacity

`permitted = plan capacity (snapshot, or the Enterprise custom capacity) + 50 × active capacity blocks`. Staff are never counted.

`CapacityService` is the single place capacity is decided:

| Method | Use |
|---|---|
| `summary($school)` | Base, additional, permitted, active, remaining, percent (for screens) |
| `canEnrol($school, $n)` / `assertCanEnrol($school, $n)` | **The student module must call this before activating an enrolment.** Throws `CapacityExceededException` (HTTP 403) when full |
| `permittedOn($subscription, $plan)` / `fits()` | Downgrade and add-on removal checks |
| `checkThresholds($school)` | Records `capacity_warning` at 90 % (`capacity.warning_percent`) and `capacity_reached` at 100 %, once for each permitted-capacity level (again only after the capacity changes) |

Active students are counted through the `ActiveEnrolmentCounter` contract. Phase 6 bound a placeholder that reported the count as unavailable. Since Phase 9 the binding is `App\Services\Students\ActiveStudentCounter`, which counts students with an active enrolment whose record is active or suspended. Every admission checks capacity under a lock on the school row. The exact rules are in [docs/12-core-school-administration/capacity.md](../12-core-school-administration/capacity.md).

## Add-ons

| Type | Recurring | Unit | Effect when paid |
|---|---|---|---|
| `student_capacity` | Yes | 50 students (fixed) | Adds capacity immediately |
| `storage` | Yes | MB | Adds to a configured plan storage allowance (Phase 13.1: refused while the plan's storage is not configured) |
| `sms_topup` | No | SMS credits | Credits the SMS wallet |
| `training` | No | — | Service; delivery tracked (pending → in progress → completed) |
| `onboarding` | No | — | Service; delivery tracked |

- Catalogue: `addons` + `prices` (`one_time`, or monthly/termly/annual for recurring) + `plan_addons` (which plans offer it). New add-ons start inactive and unpriced.
- Requests are accepted only on **active** subscriptions, for add-ons that are active, priced and offered on the school's plan. The amount is calculated by the server (recurring: prorated to the end of the current period) and a `subscription_addons` row (`pending_payment`) plus an `addon_purchase` billing action are created.
- **Nothing is activated before payment is confirmed.** On a verified payment the add-on becomes `active` (capacity/storage apply at once; SMS credits are written to the wallet ledger exactly once).
- Recurring add-ons are included in each renewal amount and expire when the subscription ends. The platform can remove a recurring add-on (with a reason); removing capacity is refused if the active students would no longer fit. No refunds are calculated.

## SMS wallet

Tables `sms_wallets` (one per school, cached balance) and `sms_wallet_transactions` (immutable ledger: `allowance`, `top_up`, `consumption`, `adjustment`, `expiry`). `SmsWalletService::credit()/consume()` lock the wallet row and write the ledger and balance in one transaction; the balance can never go negative and always equals the ledger sum.

### Termly allowance

- Each plan has `sms_allowance_per_term` (Enterprise: per-school override). **Seeded values are unset**, so no allowance is allocated until the platform sets one.
- Allocation is tied to the school's **academic term** (Phase 2 calendar), once per term: a generated column and unique index on `(school_id, allowance_term_id)` make a second allocation for the same term impossible, even under concurrency.
- `subscriptions:allocate-sms` (daily) and subscription activation allocate for the school's current term when the subscription grants access. **Monthly renewals never allocate**: renewals don't call the allocator, and the term key prevents repeats.
- Outcomes: `allocated`, `already_allocated`, `not_entitled`, `not_configured` (no allowance or no current term), `trial_excluded`, and (Phase 13.1, under the default `term_end` policy) `term_ended` for a term whose end date has passed.
- Sending SMS arrived in Phase 13: texts are charged with `SmsWalletService::consume()` when handed to the provider
  (included credits first), failed texts get a `refund` entry, and the wallet tracks included and purchased credits
  apart. Phase 13 also added the allowance expiry and trial policy, audited platform adjustments and storage quotas.
  Phase 13.1 (confirmed commercial policy): unused included credits expire when their term ends (default
  `term_end`); purchased credits never expire.
  See [docs/16-sms-storage-and-addons](../16-sms-storage-and-addons/README.md).
