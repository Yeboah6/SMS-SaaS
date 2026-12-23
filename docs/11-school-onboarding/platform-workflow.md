# Platform workflow

## Creating a school

The *Add school* form (`platform.schools.manage`) has the Phase 5 fields, plus the following optional fields.

- **School type, levels, town, address and website.** Optional, because the school can complete them in the wizard.
- **First administrator.** An email address and a role (Proprietor or Headteacher). An invitation is created and emailed through the existing Phase 4 invitation workflow, which hashes the token, sets an expiry and revokes any earlier pending invitation to the same address. The address is recorded as `school_onboardings.administrator_email`.
- **Trial plan.** Offered only to users who also hold `platform.subscriptions.manage`. It starts the standard free trial through `SubscriptionService::startTrial()`. Paid and Enterprise subscriptions are arranged afterwards from the school page's *Subscription* tab, using the Phase 6 and Phase 7 flows.

The school starts in the `onboarding` operational state with onboarding `not_started`. When the invited administrator
accepts and opens the school, the wizard starts at the first unfinished step.

## Monitoring

- **List of schools** (`/platform/schools`). Columns show onboarding status, progress, source and plan. Filters cover onboarding status (not started, in progress, completed, abandoned) and subscription (trial, paid, pending payment).
- **Onboarding tab** (`/platform/schools/{school}`). Shows status, source, who registered the school, progress, every step's state, outstanding required steps, the selected plan and any plan problem, the invitation's status and expiry, and the started, last-activity, reminder, completion and abandonment times.

## Helping a school

Both actions require `platform.schools.manage`, are throttled, and are recorded in the platform activity log.

| Action | What it does | What it never does |
|---|---|---|
| Send or resend invitation | Issues a new invitation through `InvitationService::inviteForSchool()`. The earlier pending invitation to that address is revoked. Audit `platform.school.administrator_invited`. | It never creates a user, a membership or a role. |
| Send reminder | Emails the school's active administrators a list of the outstanding steps. Audit `platform.school.onboarding_reminder_sent`. Refused when no administrator has joined yet. | It never changes any school data. |

Suspension and reactivation are unchanged (Phase 5). Platform staff have no screen for editing a school's
configuration, calendar, grading or settings. Those belong to the school.
