# Dashboard data sources

| Section | Source | State |
|---|---|---|
| Registered / active / pending setup / suspended schools | count of `schools` by `status` | real |
| School registrations (6 months) | `schools.created_at` | real; empty state when none |
| Recent school registrations | latest 5 schools with primary domain | real |
| Needs attention: open, urgent, unassigned tickets | `support_tickets` | real |
| Recent platform activity | `platform_audit_logs` | real |
| Notification preview | the signed-in administrator's `notifications` | real |
| On trial / expired schools | `school_subscriptions` status counts (Phase 6) | Live |
| Subscriptions awaiting payment / past due or in grace | `school_subscriptions` status counts (Phase 6) | Live |
| Revenue (MRR, ARR, add-on revenue) | billing | **not available** |
| Payments collected this month (net of refunds), awaiting the provider, needs review, failed payments (7 days) | `payments` | real (Phase 7), shown to users with `platform.billing.view` |
| Active students | student enrolment | **not available** |
| SMS usage | SMS | **not available** (Phase 13) |

School **account status** (`onboarding`, `active`, `suspended`, `deactivated`) is shown separately from subscription state (Phase 6). Unavailable sections are returned by the backend as `pending` with the phase they depend on and are rendered as labelled panels; nothing is estimated or invented.
