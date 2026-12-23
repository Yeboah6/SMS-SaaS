# School management

**List** — `SchoolDirectory` filters by search (name, code, subdomain, email), status, type and registration date, sorts by name, code, status or date, and paginates 15 per page. Values are validated against the allowed lists.

**Create** — `SchoolRegistrationService::create` (permission `platform.schools.manage`) in one transaction: school (`onboarding`, timezone and currency from platform settings), primary verified subdomain `<slug>.<school suffix>`, the school's 15 system roles, a profile (district) and a default `general.locale` setting. Code, slug and the resulting host must be unique; reserved subdomains and malformed slugs are rejected. The creation is audited (`platform.school.created`) and notifies platform administrators. Public onboarding is Phase 8.

**Details** — tabs: Overview (identity, edit with `platform.schools.update`), Domains, Configuration (profile, non-secret settings, academic summary), Memberships (names, emails, statuses, roles), Subscription, Usage, Activity. Configuration and Memberships are private: they need `platform.schools.view_details`, and each view writes `platform.school.details_viewed` to the audit log. Subscription and Usage show "not available". No academic or financial record can be changed from this page.

**Status** — `SchoolStatusService`:

| Action | Permission | From | To |
|---|---|---|---|
| Activate | `platform.schools.manage` | onboarding | active |
| Suspend (reason required, 5–500 characters) | `platform.schools.suspend` | active, onboarding | suspended |
| Reactivate | `platform.schools.reactivate` | suspended | active (onboarding if it was never activated) |

Each change runs in a transaction on a locked row, and the audit entry stores administrator, school, previous status, new status, reason and time. A suspended school stops resolving as a tenant (HTTP 403 "unavailable" page) because `TenantResolver` already honours the status; nothing is deleted. Subscription expiry and grace periods are not part of this phase.
