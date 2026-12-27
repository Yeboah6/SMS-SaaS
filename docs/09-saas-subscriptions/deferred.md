# Placeholders, limitations and deferred work

| Item | State in Phase 6 | Where it goes |
|---|---|---|
| Plan and add-on prices | **Intentionally unset**; entered by an administrator after costing | Operations |
| SMS allowance and storage quota per plan | Unset; set per plan when decided (until storage is set, schools on the plan cannot upload files: Phase 13.1) | Operations |
| Collecting payments, checkout, webhooks, receipts, invoices, refunds | **Done in Phase 7** (hosted checkout, verification, webhooks, invoices, receipts, refunds). Not yet verified against the provider sandboxes. | Phase 7, see docs/10-payment-and-billing |
| Revenue, MRR/ARR, failed payments on the dashboard | Phase 7 shows payments collected this month, failed payments and reviews; MRR/ARR reporting is still not built | Later |
| Active student counts | **Done in Phase 9**: `ActiveStudentCounter` counts real enrolments and admissions are capacity-checked | Phase 9, see docs/12-core-school-administration/capacity.md |
| Storage usage | Quota entitlement only; no usage measurement | Storage phase |
| Sending SMS / consumption | Wallet and ledger ready; nothing consumes yet | SMS phase (Phase 13) |
| School notification screen | `SchoolSubscriptionAlert` records stored; no school UI to read them | Later school phase |
| Entitlement enforcement on school modules | Middleware/gate/services ready; no paid school module exists yet | Each module phase |
| Refunds or credits for downgrades, removals, cancellations | None calculated (policy: no automatic refunds). Phase 7 adds manual refunds by the billing team; nothing is refunded automatically | Policy decision |
| Multi-currency | Single configured currency (GHS); schema stores currency per row | Later, if needed |
