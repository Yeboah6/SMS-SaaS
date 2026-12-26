# Portals and communication (Phase 12)

Phase 12 gives each kind of school member a home that shows only what they are allowed to see, and gives the school a
way to talk to them:

- **School administration** (`/school`): the school dashboard with people, classes, staff attendance, fees, recent
  activity, upcoming dates and announcements, each panel behind the permission that already covers its records.
- **Finance workspace** (`/school/finance`): the Phase 11 finance dashboard, extended for accountants and bursars.
- **Teacher portal** (`/portal`): profile, classes and subjects, weekly and daily timetable, today's lessons,
  attendance tasks, marks to enter, upcoming examinations.
- **Parent portal** (`/portal`): every child linked to the parent's guardian record, with profile, enrolment,
  attendance, published results and report cards, timetable, invoices, payments, receipts and online payment.
- **Student portal** (`/portal/my`): the student's own record; fees only when the school chooses to show them.
- **Communication**: a notification centre, announcements with audiences and schedules, member preferences, message
  templates, and a delivery log. In-app and email delivery; SMS is an integration point only.

Everything is built on the existing platform: tenancy (`SchoolContext`, `BelongsToSchool`), Spatie permissions with
teams, `AuditLogger`, `SchoolConfigurationService`, `TeacherScope`, `ResultsQuery`, `AttendanceSummary`,
`TimetableService`, `StudentAccountService`, `FeeCheckoutService`, `InvitationService` and Laravel notifications and
queues. No new design system, payment abstraction or student record was introduced.

> **Verification status.** Pest feature tests cover the behaviour described here (see [testing.md](testing.md)).
> Email was tested with Laravel's `array` mail transport and a deliberately failing test transport: **no email was
> delivered by a real mail server**, and no queue worker was run against the database queue. Online fee payment from
> the parent portal was tested with the payment provider **faked** (`Http::fake`). The React pages pass ESLint and
> Prettier and the production build succeeds; **no page was clicked through in a real browser**.

| Document | Contents |
|---|---|
| [portals.md](portals.md) | What each portal and dashboard shows, routes, the parent–child link, teacher and student restrictions |
| [communication.md](communication.md) | Notification centre, announcements, audiences, channels, preferences, templates, delivery log, automatic messages |
| [security-and-permissions.md](security-and-permissions.md) | New permissions and role defaults, tenant isolation, audit events, the twelve mandatory security tests |
| [operations.md](operations.md) | Mail and queue configuration, the worker and scheduler in production, failure handling |
| [database.md](database.md) | The two additive migrations |
| [testing.md](testing.md) | Test files, results, what was not verified, limitations |

## Phase 12 and Phase 13

Phase 12 stopped at the **SMS integration point**: the `sms` channel existed in the enums, the school setting
`sms_enabled` was a preference only, and `SchoolNotifier` counted messages that would have gone by SMS as
`sms_unavailable`.

> **Updated in Phase 13.** `SchoolNotifier` now sends the SMS channel through the Phase 13 SMS layer (charged to the
> school's wallet; still `sms_unavailable` when the school cannot send). Publishing an announcement uses in-app and
> email only; texts to many people go through bulk SMS, with a preview, from the announcement's "Send by SMS" button.
> See [docs/16-sms-storage-and-addons](../16-sms-storage-and-addons/README.md).
