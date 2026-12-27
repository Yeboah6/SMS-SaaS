# SaaS pricing and subscription engine (Phase 6)

How schools subscribe to the platform: plans, entitlements, billing frequencies, the trial, the subscription lifecycle, plan changes, student capacity, add-ons, the SMS wallet, scheduled processing and the boundary Phase 7 (payments) plugs into.

> **Prices are intentionally unset.** The costing exercise is not complete, so no plan or add-on price is seeded, hard-coded or shown as an example anywhere in the application or its data. A platform administrator enters prices under **Plans and pricing** when they are approved. Until a plan has a price for a billing frequency, the system refuses to create a paid subscription, renewal or upgrade at that frequency; schools can still start their free trial. SMS allowances and storage quotas per plan are also left unset for the same reason. Unset storage never means unlimited (Phase 13.1): schools on a plan without storage cannot upload files until it is set.

> **Payments arrived in Phase 7** ([docs/10-payment-and-billing](../10-payment-and-billing/README.md)): schools pay invoices through Paystack or Flutterwave hosted checkout, and verified payments reach the engine through `PaymentOutcomeReceiver` as described below.
>
> **No payment is collected in Phase 6 itself.** The engine creates *payment requests* (billing actions) and waits. Only a verified payment outcome delivered through `PaymentOutcomeReceiver` (Phase 7) can activate a subscription, renew it, apply an upgrade or activate a paid add-on. No route, button or command in Phase 6 can mark a payment as received.

| Document | Contents |
|---|---|
| [commercial-model.md](commercial-model.md) | Plans, features, capacity, billing frequencies, pricing configuration and calculations |
| [architecture.md](architecture.md) | Tables, models, services, routes, permissions, screens |
| [lifecycle.md](lifecycle.md) | States and transitions, trial, renewal, past due, grace period, expiry, cancellation, suspension, reactivation |
| [plan-changes.md](plan-changes.md) | Upgrades (immediate, prorated) and downgrades (next renewal, capacity-checked) |
| [capacity-addons-sms.md](capacity-addons-sms.md) | Student capacity, add-ons, the SMS wallet and termly allowance |
| [entitlements.md](entitlements.md) | The entitlement engine and how later modules must use it |
| [scheduled-processing.md](scheduled-processing.md) | Commands, schedule and production cron |
| [payment-integration-contract.md](payment-integration-contract.md) | What Phase 7 must implement and how it connects |
| [security-and-audit.md](security-and-audit.md) | Authorisation, tenant isolation, audit and notifications |
| [deferred.md](deferred.md) | Placeholders, limitations and work for later phases |
