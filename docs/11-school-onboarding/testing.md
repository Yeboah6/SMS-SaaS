# Testing

## Automated tests (Pest, `tests/Feature/Onboarding`)

Helpers live in `tests/Helpers/Onboarding.php`:
- `registrationPayload()` is a complete public form.
- `registrationToken()` reads the link token from the faked registration email.
- `registeredSchool()` creates a self-registered school through `SchoolRegistrationService`.
- `academicYearPayload()` and `gradingPayload()` build valid configuration forms.
- `onboardingOf()` and `schoolUrl()` are small lookups.

Mail and notifications are faked with `Notification::fake()`, so these tests prove that a mail was **handed to the
notifier**, not that it was delivered.

- **`PublicRegistrationTest`** (registration on the central host only):
  - **Validation:** the form is validated step by step; the draft is resumable and never holds the password; weak passwords and unknown roles are refused.
  - **Subdomains:** format, reserved names, taken names and suggestions.
  - **Before confirmation:** nothing is created; the password and token are stored only as hashes and the payload is encrypted.
  - **Confirmation:** creates the verified user, the school (status onboarding), the domain, a Proprietor membership, the onboarding record and the trial. It also writes the audit entry and sends the welcome mail.
  - **Repeated links:** a link used twice never creates a second school.
  - **Existing accounts:** the response is identical, the account is never taken over, the owner must sign in, and its password is unchanged.
  - **Duplicates and expiry:** expired links are refused; duplicate schools are refused by email or by name and town; earlier pending registrations are replaced.
  - **Browser input:** browser-supplied ids, prices and roles are ignored.
  - **Limits:** the per-email rate limit applies.
  - **Plans:** paid needs a configured price and creates a payment request, never an active plan; Enterprise needs "Talk to us"; one trial per founder; an engine refusal is kept on the plan step.
  - **Audit:** no secrets appear in audit logs.
- **`OnboardingWizardTest`**:
  - **Routing:** managers are sent to the wizard; members without the settings permission see the dashboard and are kept out of the wizard; schools created before Phase 8 are unaffected.
  - **Plans:** trial through the engine, with a second trial refused; one payment request reused on retry and never activated without payment; Enterprise recorded, not subscribed.
  - **Steps:** each step is checked against live data; steps can be saved and revisited; only optional steps can be skipped; completion is refused while steps are missing and re-checks requirements.
  - **Completion:** activates an `onboarding` school but never a suspended one, sends notifications, and shows dashboard reminders.
  - **Lifecycle:** abandonment, a single reminder per quiet period, and resumption.
  - **Audit and isolation:** step audits stay in the school log; one school cannot act on another's onboarding.
- **`SchoolConfigurationTest`**:
  - **Access:** permissions on every settings page, and every page renders.
  - **Information and branding:** school information validation; colour format; logo type, size and dimension checks, storage folder, replacement and removal.
  - **Academic calendar:** any number of terms; invalid calendars refused; year overlap within one school only; duplicate codes refused; one current year and term; closing; another school's records return 404 and its terms cannot be moved.
  - **Grading:** the first scale is the default and the default can be switched; overlapping, inverted, duplicate and out-of-range grades are refused; another school's scales are hidden; nothing is created automatically.
  - **Settings:** attendance cross-checks; finance currency; SMS is a preference only and never touches the wallet.
  - **Address:** the subdomain change, reservation of the old address, the redirect and the audit entry.
- **`PlatformOnboardingTest`**:
  - **Creation:** the extended form creates a school with an onboarding record, an invitation and a trial; the minimal Phase 5 form still works; Enterprise trials, invalid roles and missing permissions are refused.
  - **Monitoring:** the onboarding tab and the onboarding and subscription filters.
  - **Assistance:** invitations are resent through the existing workflow; reminders only when someone has joined, without changing data.
  - **End to end:** platform creation, then invitation, then the wizard, then completion.
  - **Hosts:** the onboarding endpoints do not exist on school hosts.

Updated existing tests:
- `tests/Feature/Schema/MigrationsTest.php` now includes the Phase 8 tables.
- `tests/js/layouts.test.jsx` now checks the school *Settings* navigation item and the school colour badge.

## What was not verified

| Area | Status |
|---|---|
| Browser | No browser was available. The pages were verified by TypeScript, the Vite build, Inertia page assertions in the tests and the JS layout tests. They were not clicked through. |
| Email delivery | Not tested. Tests use the fake notifier; development uses `MAIL_MAILER=log`. |
| Wildcard DNS / TLS / proxy | Not set up or tested; see [domains-dns-ssl.md](domains-dns-ssl.md). Tests resolve hosts through Laravel's test client. |
| Payments | Onboarding only creates Phase 6 payment requests. Paying them uses Phase 7, which has itself been tested only with faked provider APIs. |
| Scheduler | `onboarding:process` is tested by calling the command; the cron entry is not part of the tests. |
