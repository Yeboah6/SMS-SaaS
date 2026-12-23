# Commercial model

## Plans

Seeded by `SubscriptionCatalogueSeeder` (idempotent, runs from `DatabaseSeeder`). Every plan has **unlimited staff accounts**; nothing in the engine counts or limits staff.

| Plan | Code | Included active students | Notes |
|---|---|---|---|
| Starter | `starter` | 200 | Core functionality |
| Standard | `standard` | 500 | Starter + advanced analytics, enhanced grading, audit, import/export |
| Professional | `professional` | 1,000 | Standard + custom reports, advanced audit, automation, API access, priority support |
| Enterprise | `enterprise` | Custom (agreed per school) | Professional + multi-campus, custom integrations, custom storage/SMS arrangements, dedicated onboarding, SLAs, enterprise configuration |

Plans are data, not code. Administrators can create further plans, rename them, reorder them, change capacities (never below what a school on the plan is using: a plan in use cannot have its capacity reduced), activate and deactivate them. New plans start **inactive** with the core features. A deactivated plan cannot be chosen, but subscriptions already on it continue and renew.

## Features (entitlements)

Each plan has a configurable list of feature keys (`plan_features`). Code checks **features, never plan names** (`EntitlementService::authorize($school, Feature::ApiAccess)`). Keys are defined in `App\Enums\Subscriptions\Feature`:

`core.modules`, `portals.standard`, `administration.standard` (core: always included, cannot be removed), `analytics.advanced`, `grading.enhanced`, `audit.standard`, `data.import_export`, `reports.custom`, `audit.advanced`, `automation`, `api.access`, `support.priority`, `campus.multi`, `integrations.custom`, `arrangements.storage_sms`, `onboarding.dedicated`, `support.sla`, `configuration.enterprise`.

The seeded matrix follows the approved plan descriptions (Starter ⊂ Standard ⊂ Professional ⊂ Enterprise). Removing a feature from a plan that schools are using is refused, so nobody loses a feature mid-period.

Each subscription keeps a **plan snapshot** (`plan_snapshot`: name, capacity, features, allowances) taken when it starts, renews or changes plan. Entitlements come from the snapshot, so editing a plan's catalogue entry never changes what a school has already paid for in the current period; the new definition applies from the next renewal.

## Billing frequencies

| Frequency | Period | Price |
|---|---|---|
| Monthly | 1 calendar month | Configured monthly price |
| Termly | `SUBSCRIPTION_TERMLY_MONTHS` months (default 4) | Configured termly price |
| Annual | 12 months | **Derived**: monthly × 12 × (100 − discount)/100 |

Periods advance with `addMonthsNoOverflow` (31 January + 1 month = 28/29 February). Termly billing is a fixed-length commercial period and is deliberately independent of the school's academic calendar (school term dates differ per school); the **SMS allowance** is the one thing tied to academic terms (see [capacity-addons-sms.md](capacity-addons-sms.md)).

## Pricing configuration

- Currency: `SUBSCRIPTION_CURRENCY`, default **GHS**. Amounts are stored as `decimal(12,2)` and carried in code as `App\Support\Money` (brick/math `BigDecimal`), never floats. The browser receives amounts as strings and formats them without converting to numbers.
- An administrator sets the **monthly** and **termly** price of each plan. The **annual** price cannot be entered: it is derived and stored with `is_derived = true` whenever the monthly price changes, and removed when the monthly price is removed.
- `annual_discount_percent` (config `subscriptions.billing.annual_discount_percent`, default `10`) gives `Annual = Monthly × 12 × 0.90`. Example of the formula only: a monthly price of 250.00 gives 250.00 × 12 × 0.90 = 2,700.00.
- Price history: changing a price closes the current row (`superseded_at`) and inserts a new one (`effective_from`). A generated column enforces one current price per plan/add-on, frequency and currency. Prices must be greater than zero (database CHECK).
- A price change applies to **new subscriptions and renewals raised after the change**. A renewal payment request is created 7 days before the period ends (`renewal_lead_days`) using the price current at that moment; once raised it keeps that quoted amount, and is recalculated only when the school's own plan, terms or recurring add-ons change before it is paid. If no price exists when a renewal is due, no request is created, the problem is logged and recorded in the subscription history, and the period ends unpaid (grace period) like any other unpaid renewal.
- Enterprise (any plan with custom capacity) may have a negotiated price per school (`price_override`), set only by platform users with `platform.billing.manage`; without one, the plan's configured price applies, and without either, no paid subscription can be created.

## Rounding rules

- One half-up rounding to 2 decimals per resulting amount (`Money::round()`); intermediate values keep full precision.
- Proration fraction = remaining whole seconds ÷ period seconds, computed to 10 decimal places and **rounded down**, so a school is never charged for time it does not get.
- Upgrade charge = (new period price − current period price) × remaining fraction, rounded half-up; never negative.
- Recurring add-on bought mid-period = unit price × quantity × remaining fraction, rounded half-up.

## Capacity blocks

Additional active-student capacity is sold in blocks of `subscriptions.capacity.block_size` (**50**). The seeded add-on `student-capacity-50` is attached to every plan, recurring, and unpriced.
