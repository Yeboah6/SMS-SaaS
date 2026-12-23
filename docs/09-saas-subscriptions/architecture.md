# Architecture

## Tables (3 migrations, `2026_12_22_00000{1,2,3}`)

| Table | Scope | Purpose |
|---|---|---|
| `subscription_plans` | Platform | Plans: code, name, capacity / custom capacity, SMS allowance, storage, order, active |
| `plan_features` | Platform | Feature keys per plan (unique per plan) |
| `addons` | Platform | Add-on catalogue: type, unit quantity, active |
| `plan_addons` | Platform | Which plans offer which add-ons |
| `prices` | Platform | Price history for plans and add-ons (frequency, currency, amount, derived flag, effective/superseded); one current price per owner+frequency+currency |
| `school_subscriptions` | School | The school's single subscription: plan, status, frequency, price, snapshot, overrides, trial/period/grace/cancel/suspend dates |
| `subscription_billing_actions` | School | Payment requests awaiting a verified payment |
| `subscription_periods` | School | One row per trial or paid period |
| `subscription_changes` | School | Upgrades and downgrades (one open per subscription) |
| `subscription_addons` | School | Purchased add-ons and delivery status |
| `subscription_events` | School | Append-only history |
| `sms_wallets`, `sms_wallet_transactions` | School | SMS balance and immutable ledger (one allowance per academic term) |

Money columns are `decimal(12,2)`; non-null timestamps are `datetime`. Uniqueness that depends on state (current price, open change, allowance per term) uses MySQL generated columns, as in earlier phases.

## Code

```
app/Enums/Subscriptions/          SubscriptionStatus, BillingFrequency, Feature, AddonType, BillingAction*, SubscriptionChange*, SubscriptionAddonStatus, FulfilmentStatus, SmsTransactionType, SubscriptionEventType
app/Models/Subscriptions/         SubscriptionPlan, PlanFeature, Addon, Price, SchoolSubscription, SubscriptionBillingAction, SubscriptionPeriod, SubscriptionChange, SubscriptionAddon, SubscriptionEvent, SmsWallet, SmsWalletTransaction
app/Support/Money.php             Decimal money value (brick/math)
app/Contracts/Subscriptions/      ActiveEnrolmentCounter, PaymentOutcomeReceiver
app/Services/Subscriptions/
  PricingCalculator               annual derivation, proration, quantities
  PriceResolver                   current price lookup; refuses undefined prices
  SubscriptionService             trial, subscribe, upgrade, downgrade, cancel, suspend, terms (entry points, authorised)
  SubscriptionEngine              state transitions, activation, renewal, rollover, grace, expiry, applying changes
  SubscriptionLocks               tenant guard + transaction + row locks
  BillingActionService            payment requests
  PaymentOutcomeHandler           PaymentOutcomeReceiver implementation (Phase 7 entry point)
  AddonPurchaseService            add-on requests, removal, delivery
  EntitlementService, SchoolEntitlements, CapacityService
  SmsWalletService, SmsAllowanceService
  SubscriptionProcessor           scheduled tasks
  PlanCatalogueService, AddonCatalogueService
  SubscriptionHistory, SubscriptionNotifier, SubscriptionPresenter
app/Policies/                     SchoolSubscriptionPolicy, CataloguePolicy
app/Http/Middleware/EnsureEntitlement.php   alias `entitled`
app/Console/Commands/             ProcessSubscriptions, AllocateSmsAllowances
app/Notifications/Subscriptions/  SchoolSubscriptionAlert
database/seeders/SubscriptionCatalogueSeeder.php
```

## Routes

Platform (`routes/platform.php`, central host, prefix `/platform`):

| Route | Permission |
|---|---|
| `GET plans`, `addons`, `subscriptions`, `subscriptions/activity`, `plans/{plan}`, `addons/{addon}`, `subscriptions/{subscription}` | `platform.subscriptions.view` |
| `GET plans/create`, `POST plans`, `PATCH plans/{plan}`, `PUT plans/{plan}/features|prices|addons`, `POST plans/{plan}/status`, same for `addons` | `platform.plans.manage` |
| `POST schools/{school}/subscription[/trial]`, `POST subscriptions/{s}/upgrade|downgrade|cancel|suspend|unsuspend|addons|changes/{c}/cancel|addons/{p}/remove`, `PUT subscriptions/{s}/terms|addons/{p}/fulfilment` | `platform.subscriptions.manage` (+ policy checks per action) |

School (`routes/school.php`, school host): `GET /school/subscription` (`subscription.view`); `POST /school/subscription`, `/trial`, `/upgrade`, `/downgrade`, `/cancel`, `/addons`, `/changes/{change}/cancel` (`subscription.manage`, throttled 30/min).

## Screens

| Page | Path |
|---|---|
| Subscriptions (list, KPIs, filters) | `pages/platform/subscriptions/index.jsx` |
| Subscription detail (overview, entitlements, capacity, SMS, changes, custom terms, payment requests, add-ons, periods, history, actions) | `pages/platform/subscriptions/show.jsx` |
| Subscription activity | `pages/platform/subscriptions/activity.jsx` |
| Plans and pricing / plan detail / new plan | `pages/platform/plans/*` |
| Usage and add-ons / add-on detail / new add-on | `pages/platform/addons/*` |
| School: Subscription | `pages/school/subscription/index.jsx` |
| Platform school detail → Subscription tab, platform dashboard KPIs | updated Phase 5 pages |

Shared components live in `resources/js/components/subscriptions/`. Amounts are formatted with `formatMoney()` from decimal strings; an unset price is shown as "Price not set".
