# Placeholders and deferred work

| Item | Status in Phase 5 | Arrives |
|---|---|---|
| Subscriptions, trial and expired counts | **Delivered in Phase 6** — see [09-saas-subscriptions](../09-saas-subscriptions/README.md) | Phase 6 (done) |
| Billing, payments, failed payments, renewals, revenue (MRR/ARR) | Billing and payments implemented in Phase 7 (sidebar enabled, dashboard shows collected/failed/review); MRR/ARR reporting not built | Later (revenue reporting) |
| Usage and add-ons | Done. The school page's Usage tab shows student capacity, storage and SMS figures to users allowed to see them (updated 2026-12-28) | Phases 6, 9, 13 (done) |
| Active student count | Done. The Usage tab shows capacity and the active student count (numbers only) to users with `platform.subscriptions.view`; others see a "No access" notice (updated 2026-12-28) | Phase 9 counter (done) |
| SMS usage, allowances | Done. Shown to users with `platform.sms.view` | Phase 13 (done) |
| Subscription and payment notification categories | Subscription alerts from Phase 6; payment received/failed/review/refund/overdue alerts from Phase 7 | Done |
| Editing platform role permissions in the UI | read-only by design | when a safe workflow exists |
| School-side support tickets | not built (model supports `forSchool`) | later phase |
| Changing the central domain / school suffix from the UI | read-only; set in `.env` with DNS | deployment tooling |
| School audit log viewer for platform admins | not built (private to each school) | audit phase |
| Public school onboarding | not built | Phase 8 |
