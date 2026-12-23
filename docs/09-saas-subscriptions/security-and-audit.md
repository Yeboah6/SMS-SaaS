# Security, permissions and audit

## Permissions

| Permission | Who (defaults) | Allows |
|---|---|---|
| `platform.subscriptions.view` | Super Admin, SaaS Administrator, Billing Administrator, Sales Administrator | Subscription list, detail, activity, plans and add-ons (read-only) |
| `platform.subscriptions.manage` | Super Admin, SaaS Administrator, Billing Administrator | Start trials, create payment requests, upgrades, downgrades, cancellations, suspension, custom terms, add-on requests/removal |
| `platform.plans.manage` | Super Admin, SaaS Administrator, Billing Administrator | Create/edit plans and add-ons, set prices, features, availability, activate/deactivate |
| `platform.billing.manage` (Phase 5) | Super Admin, Billing Administrator | Required additionally to set a negotiated Enterprise price |
| `subscription.view` (school) | Proprietor, School Administrator, Accountant, Bursar | The school's Subscription page |
| `subscription.manage` (school) | Proprietor (all school permissions) | Trial, choose/upgrade/downgrade plan, cancel, request add-ons |

New permissions are created by `access:sync` (also run by the seeders). Routes use `can:` middleware; every service method re-authorises with policies (`SchoolSubscriptionPolicy`, `CataloguePolicy`) so they are safe when called from elsewhere.

## Tenant isolation

- All school-owned subscription tables use `BelongsToSchool` and composite foreign keys `(row, school_id)`; a school context can only see its own rows.
- School routes take the school from the tenant host (`SchoolContext`), never from input. Platform routes run outside school hosts (school hosts return 404 for `/platform/*`).
- Platform code works on a school explicitly (`runAs($school)` inside `SubscriptionLocks`).

## Commercial integrity

- Prices, capacities, allowances and amounts are never accepted from schools. A school request carries only a plan and frequency; extra fields are ignored (tested).
- Annual prices cannot be entered; they are derived.
- No route can mark a payment paid, activate a subscription or allocate a paid add-on (tested by scanning the route list).
- Money uses decimal arithmetic end to end.

## Audit

- `subscription_events`: append-only lifecycle history (model blocks updates and deletes).
- `AuditLogger`: platform actions are written to `platform_audit_logs` (`platform.subscription.*`, `platform.plan.*`, `platform.addon.*`, `platform.price.plan_updated` / `platform.price.addon_updated` with old and new amounts); school actions (`subscription.*`) to the school's `school_audit_logs`.
- Platform activity log has a **Subscriptions** category.

## Notifications

Sent after commit, only for events that actually happened: trial started / ending / expired, renewal approaching (when a renewal request is raised), grace started / ending, expired, cancelled, activated / reactivated, upgrade requested / completed, downgrade scheduled / postponed, add-on purchased, suspended. Platform users with `platform.notifications.view` get a `PlatformAlert` (bell and notification centre; category Subscription, or Payment for past-due/grace events, respecting the platform notification preferences); for school-relevant events, active school members with `subscription.view` also get a `SchoolSubscriptionAlert` stored in `notifications` (a school notification screen arrives in a later phase). No payment-received or renewal-completed notification can be sent without a verified payment.
