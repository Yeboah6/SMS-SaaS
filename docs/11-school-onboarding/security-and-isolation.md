# Security, tenant isolation and audit

## Tenant isolation

- **School identity.** The school is always the one resolved from the request host (`SchoolContext`). No endpoint accepts a school id from the browser, and any submitted `school_id` is ignored.
- **Global scope.** Onboarding records, grading systems and bands, academic years and terms, settings and audit logs all use the fail-closed `BelongsToSchool` scope. Route model binding therefore cannot load another school's year, term or grading scale; the request returns 404.
- **Database guards.** A composite foreign key (`grading_bands` → `grading_systems(id, school_id)`) stops a band from belonging to one school while pointing at another's scale. Unique indexes are per school.
- **Platform reads.** Platform-wide reads (the school list and the onboarding summary) run in the platform context, use the explicit `forSchool()` scope, and only read.
- **Logo files.** Logo files live under the school's own folder, and deletion checks ownership first (`SchoolStorage::assertOwned`).

## Permissions

| Action | Requires |
|---|---|
| Wizard, settings, academic calendar, grading, domain | Active membership of the school + `school.settings.manage` |
| Plan choice in the wizard | The above + `subscription.manage` (checked by `SubscriptionService`) |
| Creating a school (platform) | `platform.schools.manage`; adding a trial also needs `platform.subscriptions.manage` |
| Invitation and reminder (platform) | `platform.schools.manage` (`SchoolPolicy::assistOnboarding`) |

The founding administrator receives Proprietor or Headteacher, which are the roles that hold every school permission.
Completing onboarding grants nothing. Membership, school status, subscription entitlements and permissions are checked
exactly as before.

## Secrets and personal data

- **Passwords.** Hashed with bcrypt. A pending registration keeps only the hash, and erases it once the registration is completed, expired or cancelled. The session draft never contains the password.
- **Tokens.** Registration and invitation tokens are stored only as SHA-256 hashes. The plain token appears only in the email.
- **Registration payload.** Encrypted at rest with the application key.
- **Audit logs.** `AuditLogger` strips any key containing `password`, `token`, `secret` or `hash`. Onboarding audit entries record field names, never field values.
- **Logs.** Nothing in this phase logs request bodies or credentials. With `MAIL_MAILER=log`, the *email body* (which contains the link) is written to the log file. That is development only.
- **Existing accounts.** The responses never reveal whether an email address has an account (see [public-registration.md](public-registration.md)).

## Audit events

**School log:**
- `onboarding.step_completed`, `onboarding.step_skipped`, `onboarding.plan_selected`, `onboarding.resumed`, `onboarding.completed`, `onboarding.abandoned`, `onboarding.reminder_sent`
- `school.profile.updated`, `school.branding.updated`, `school.branding.logo_updated`, `school.branding.logo_removed`
- `school.domain.changed`, `school.settings.{attendance,finance,notifications}_updated`
- `academic_year.*`, `academic_term.*`, `grading.*`, `school.administrator_assigned`, plus the existing `invitation.*` events

**Platform log:**
- `school.registered`, `platform.school.created`
- `platform.school.administrator_invited`, `platform.school.onboarding_reminder_sent`

## Notifications

| Notification | To | Channel |
|---|---|---|
| Registration link | The address being registered (on demand) | Mail |
| School registered | The founder | Mail |
| Set-up reminder | Active school administrators | Mail |
| Set-up completed | Active school administrators | Mail |
| New school registered / set-up completed / Enterprise requested | Platform notification centre | Database (Phase 5) |
| Administrator invitation | Invited address | Mail (Phase 4 notification) |

Mail is sent through the configured mailer. The application never reports that an email was *delivered*, only that it
was sent to the mailer.
