# Testing

## Backend (`php artisan test`)

Tests run on the MySQL database `sms_saas_testing` (create it first). `tests/TestCase.php` refuses to run if the MySQL database name does not end in `_testing`, so the application database `sms_saas` can never be refreshed by a test run. Phase 1 tests are PHPUnit classes; Phase 2 tests are Pest and run in the same suite.

- `tests/Feature/FoundationTest.php` – welcome page, `/up` and `/health`, guest redirects, the three workspace pages, route names, 404 and 403 pages.
- `tests/Feature/Auth/AuthenticationTest.php` – login page, successful and failed login, logout, registration disabled, password reset flow.

## Frontend (Vitest, `npm test`)

- `tests/js/layouts.test.jsx` – platform, school and portal layouts render with their brand, navigation, notification area and profile
  menu; breadcrumbs, placeholder panel and button defaults.

## Not covered by automated tests

- CSRF protection is Laravel's default `web` middleware behaviour; Laravel disables it while testing, so it is not asserted.
- Visual and responsive checks must be done in a browser.

## Phase 2 database tests (Pest, `tests/Feature/Database`, `tests/Feature/Schema`)

- Schools: defaults, ULID public id, unique slug, soft deletes, reserved slug, status scopes.
- Domains: correct school association, lower-casing, global uniqueness, one primary per school, cascade on permanent delete.
- Profile and settings: one profile per school, unique setting per school/category/key, typed values.
- Academic calendar: years and ordered terms, unique names, one active year and term per school, composite foreign key, date check, restrict on delete, soft delete leaves history.
- Migrations: fresh install, rollback and re-run, no future-phase tables, no library tables.
- Seeder: idempotent development school.

## Phase 3 tenancy tests (Pest, `tests/Feature/Tenancy`)

Two real schools (Bright Future Academy, Royal Academy) with domains, academic years and terms are created in MySQL for each test.

- `TenantResolverTest`: host to school resolution, central hosts, unknown hosts, case/port normalisation, inactive and reserved domains, custom-domain verification, lifecycle states, per-instance caching.
- `SchoolContextTest`: states, `runAs` restoration, scoped lifetime, context per request, clearing and no leakage between sequential requests.
- `DatabaseIsolationTest`: reads, filters, updates, deletes, creates, mass assignment, ownership changes, relationships, fail-closed behaviour, explicit platform access.
- `RouteIsolationTest`: school/platform route separation, unknown domains, route-model-binding with another school's id, forwarded host header, shared Inertia tenant props, suspended and deactivated pages.
- `StorageAndJobsTest`: storage paths and traversal protection, job context restoration and cleanup, platform jobs, suspended schools.

Phase 2 database tests run in an explicit platform context (`tests/Pest.php`).

## Phase 4 access tests (Pest, `tests/Feature/Access`)

- `AuthenticationTest`: sign in and out, generic failure message, suspended accounts, mid-session suspension, throttling, password reset.
- `MembershipTest`: several schools per user, duplicates, status gates (active / invited / suspended / revoked), no membership, transitions, revoke keeps history, self and higher-privilege protection, cross-school identifiers.
- `SchoolRolesTest`: roles do not cross schools, custom roles, system roles fixed, platform permissions rejected, escalation and self-grant blocked, assignment rules.
- `PlatformAccessTest`: platform routes, school users rejected, proprietor is not Super Admin, platform role matrix, platform role assignment protections.
- `InvitationTest`: hashed tokens, new and existing users, expired / revoked / reused / wrong-email tokens, duplicate memberships, role tampering, cross-school tokens.
- `ContextIsolationTest`: no permission leaks between domains, users or requests; the permission team follows the tenant and resets.
- `TenantRoleIsolationTest` (Phase 9.2): the same `User` object keeps only the current school's roles: switching schools back and forth, no or suspended membership, platform and school roles kept apart, no team left after requests, queued jobs or a worker reset, and an administrator of one school accepting an invitation to another.
- `ProvisioningAndSeedingTest`: Super Admin command, no web registration, idempotent seeding, default permission mapping.
- `AuditTest`: events recorded with actor and school, no secrets stored.
- `RoleAssignmentPolicyTest` (Phase 10.1), staff administration kept apart from academic work:
  - the default roles: the School Administrator has `roles.assign_teaching` but not `marks.enter` or `report_cards.remark`; the teacher roles keep them;
  - an administrator invites to every teaching role, and assigns and removes one, audited, without receiving either permission; the invited teacher has every teaching permission;
  - no way for the administrator to take the permissions: not by self-assignment, a custom role, editing a system role, or giving out a custom role that carries them;
  - leadership, examination, finance and platform roles are refused, and the Access page offers only the roles the user may give out;
  - roles stay inside one school, and a user's permissions in one school, or their right to give out teaching roles, do not count in another (same `User` object, switching back and forth);
  - teachers of every kind are suspended, reinstated and revoked, audited; nobody may reinstate, or change the roles of, someone with more permissions.

JavaScript: `tests/js/authorization.test.js` checks the display helpers.

## Phase 5 platform administration tests (Pest, `tests/Feature/Platform`)

- `PlatformSecurityTest`: guests, school administrators and school permissions are refused on every platform page; role-by-route matrix; mutating requests need permission; additive permission sync.
- `SchoolManagementTest`: list, search, filters, sorting, pagination, creation and its side effects, duplicate and reserved subdomains, details and private-data permission, audit of detail views, cross-school isolation, update, suspend / reactivate / activate with reasons and audit, tenant resolution after suspension, dashboard data.
- `PlatformUserManagementTest`: listing only platform users, filters, creation and password setup, role assignment, escalation protections, account status, no school-user enumeration, read-only roles page, CLI command.
- `NotificationCentreTest`: recipients, per-user read state and isolation, filters, shared props, settings switches.
- `ActivityLogTest`: recorded events, filters, pagination, secret removal, read-only.
- `SupportTicketTest`: creation, validation, listing and filters, assignment rules, status transitions, replies and internal notes, permissions, school isolation.
- `PlatformSettingsTest`: defaults, saving and effect on new schools, validation, no secrets, audit, logo upload, permissions.

Regression for Phases 1–4 is the existing suite (authentication, tenancy, membership, roles, invitations), which still runs unchanged except where it needed real platform roles.

## Phase 6 subscription tests (Pest, `tests/Feature/Subscriptions`)

Helpers in `tests/Helpers/Subscriptions.php` (`seedPlans`, `pricePlan` with test-only amounts, `activeSubscription`, `confirmPayment`/`failPayment` through `PaymentOutcomeReceiver`, `fakeActiveStudents`). No price is ever seeded; tests configure prices the way an administrator would.

- `PlansAndPricesTest`: seeded catalogue without prices, annual derivation (monthly × 12 × 0.90) and rounding, price history, undefined prices refused, feature/capacity protections for plans in use, catalogue permissions.
- `TrialTest`: 14-day trial without payment, full plan entitlements, one trial per school whoever asks, refused after any subscription history, no school-started Enterprise trial, server-side expiry before the scheduler runs, reminders once, school account status kept separate.
- `LifecycleTest`: pending subscriptions grant nothing, activation on verified payment only, trial conversion, wrong amount/currency and second payments rejected, renewal raised ahead and paid without gaps, past due, grace period of 7 days set once and expiry, payment during grace renews from the original period end, cancellation at period end keeping data, reactivation after payment, suspension and restore.
- `PlanChangeTest`: proration and half-up rounding, upgrade only after payment, free trial upgrade, expired quotes refused, downgrade billed at renewal, cancelling a downgrade, downgrade blocked by capacity without touching enrolments, direction checks and one open change.
- `CapacityAndAddonsTest`: capacity summary, enrolment guard, blocks of 50, prorated recurring add-ons, activation only after payment, SMS top-up credited once, removal capacity check, delivery tracking.
- `SmsAllowanceTest`: once per school and academic term, duplicate refused by the database, no allocation on monthly renewals, new term allocates again, unset allowance or no access allocates nothing, ledger/balance consistency and no overdrafts.
- `SubscriptionSecurityTest`: tenant isolation, school/platform permissions, schools cannot set prices or terms, Enterprise price needs billing permission, no payment-confirming route exists, duplicate failure events.
- `SubscriptionPagesTest`: platform and school pages render with the right data and permissions, filters, unset prices shown as unset, HTTP catalogue changes, school input ignored for prices, dashboard and school detail data, `subscriptions:process` idempotency.

`tests/Feature/Schema/MigrationsTest.php` now lists the Phase 6 tables as implemented and still asserts that payment, invoice, refund and student tables do not exist. `tests/js/layouts.test.jsx` now expects Subscriptions to be a live link and Billing and payments to remain "Soon".

## Phase 7 payment and billing tests (Pest, `tests/Feature/Payments`)

Helpers in `tests/Helpers/Payments.php`: `configurePaymentProviders` (obviously fake test-format keys set in config,
never real credentials), `providerApi` (replaceable `Http::fake` routes for the Paystack and Flutterwave APIs; any
unexpected provider call gets a 418), response builders for Paystack and Flutterwave, `paystackSignature` (the
current `t=…,v1=…` HMAC-SHA512 scheme) and `payInvoice` (checkout plus provider-confirmed verification through the
real services). **No test reaches a real provider**: these tests prove our logic against the documented API shapes,
not that the sandboxes or real webhook deliveries work.

- `CheckoutTest`: invoices issued for billing actions with snapshots; server-side amount in pesewas and channels, with
  browser-supplied amount/currency ignored; the return URL alone never activates anything, a provider-confirmed
  success activates once with invoice paid and receipt issued; amount and currency mismatches go to review; failover
  to Flutterwave when Paystack is unreachable; a pending checkout keeps its provider and reference; an unknown outcome
  is verified before another attempt; declined payments can be retried; permission, tenant, provider, method and
  cancelled-invoice checks; no online payment without a configured provider.
- `WebhookTest`: signed Paystack events re-verified with the API before anything is applied; duplicate deliveries and
  the return page do not apply twice; invalid, missing, expired, body-mismatched and (by default) legacy signatures are
  rejected without processing; legacy signatures accepted only when enabled; malformed events (400) and unknown
  providers (404); a forged success is checked against the API; late failure events never downgrade a confirmed
  payment; unknown references recorded as unmatched; Flutterwave `verif-hash` and verification by transaction id;
  a transaction id belonging to another reference goes to review; no secrets or signatures stored; unconfigured
  provider refused.
- `FulfilmentTest`: an SMS top-up paid through Phase 7 credits the wallet once however often it is verified; a paid
  upgrade changes the plan once; money received for a request withdrawn mid-checkout is receipted but flagged "Paid
  but not applied" and nothing is credited.
- `BillingAdministrationTest`: partial then full refunds, no refund beyond the amount paid, entitlements untouched; one
  open refund per payment, refund status refresh, provider rejections recorded; refund/reconcile/view permissions;
  manual verification applies only a provider-confirmed result and no route sets a status; duplicate successful
  attempts flagged for review without double fulfilment, review closing; platform screens built from real records;
  providers page without credentials; default provider and provider switches; PDFs for the owning school and platform
  only; school billing page; `payments:process` expiry of abandoned checkouts, overdue invoices and idempotency.

Phase 7 also updated three earlier tests whose assertions described the pre-payment state: the schema test now
expects the payment tables, the Phase 6 route-boundary test lists the exact payment routes Phase 7 added (any new one
fails it), and the dashboard tests expect real payment figures instead of a "pending" payments panel. The layout test
now expects the Billing and payments navigation item to be enabled.

## Phase 8 onboarding tests (Pest, `tests/Feature/Onboarding`)

`PublicRegistrationTest`, `OnboardingWizardTest`, `SchoolConfigurationTest` and `PlatformOnboardingTest`, with helpers in
`tests/Helpers/Onboarding.php`. What each covers is listed in
[docs/11-school-onboarding/testing.md](../11-school-onboarding/testing.md). `phpunit.xml` sets
`APP_URL=http://admin.platform.test`, so tests never pick up a developer's `.env` port in generated links.

## Phase 9 core school administration tests (Pest, `tests/Feature/People`)

Helpers in `tests/Helpers/People.php`:

| Helper | What it sets up |
|---|---|
| `peopleSchools()` | Two schools on 15 January 2027, each with a current 2026/2027 academic year; Bright Future on an active Starter subscription with a chosen capacity |
| `setCapacity()` | Sets the school's capacity override |
| `makeClass()` | A class, with optional streams |
| `makeApplicant()`, `admitStudent()` | A student created through `StudentService`; `admitStudent` also admits them |
| `makeTeacher()` | A teacher or staff member created through `StaffService` |
| `peopleSettings()` | Changes Settings → People |

| Test file | What it covers |
|---|---|
| `CapacityIntegrationTest` | Which students count (active and suspended do; applicants, leavers, deleted records and other schools do not); refusal at capacity with the message and nothing half-created; no subscription means no enrolment; a class change keeps the count; the school lock is taken before the count; one active enrolment per student in the database; an over-capacity import refused as a whole; capacity notices |
| `StudentRecordsTest` | Admission numbers (format, per school, manual numbers only when allowed, collisions, never reused); a browser `school_id` ignored; other schools' records give 404; status transitions and their messages; class and stream history; deleting only unenrolled applicants; sensitive fields hidden, never written without permission, never logged; route permissions; server-side search, filters and wildcard escaping |
| `GuardiansTest` | Links, flags and the single primary contact (database enforced); custom relationship types; no account ever created; duplicate phone and email warnings; cross-school isolation; deletion rules |
| `StaffAndIdentityTest` | Identity generation, duplicate names and transliteration; on-request identities; platform-wide uniqueness; the namespace setting and protection of other schools' namespaces; regeneration (permission, retirement, audit, notification, never reused); invitation with the identity explanation and account linking on acceptance; employment status without and with account suspension; deletion rules |
| `NotesAndDocumentsTest` | Note visibility, revisions, author-only editing, soft deletion, encryption and audit without content; private document storage, authorised download, other people's URLs give 404, validation, medical documents restricted; private photos |
| `ImportExportTest` | Templates; header, row and duplicate validation with file row numbers; an Excel-style workbook (shared text, date numbers, omitted empty rows); an enrolling import refused at upload when the date is after the academic year; preview creates nothing; confirmation, guardians, failed-row download; cancellation; permissions and isolation; export filters, sensitive columns, formula escaping and audit |
| `ClassesAndSubjectsTest` | Unique names and codes, class teachers, class capacity, streams within their class, deletion rules, subjects linked only within the school, permissions |

Phase 9 also updated two earlier tests. The schema test now expects the Phase 9 tables and lists later-phase tables
that must not exist. The layout test checks the People and Academics navigation by permission.

## Phase 10 academic management tests (Pest, `tests/Feature/Academics`)

Helpers in `tests/Helpers/Academics.php`:

| Helper | What it sets up |
|---|---|
| `academicSchools()` | Two schools on Friday 15 January 2027 at 09:00, each with a 2026/2027 year and three terms (first closed, second active from 5 January to 9 April, third planned) |
| `makeTerms()` | The three terms of a year |
| `classAt()` | A class at a level, with optional streams |
| `enrolStudent()` | A student admitted and enrolled through the Phase 9 services |
| `subjectFor()` | A subject linked to classes |
| `teacherAccount()` | A user account with a teacher role, linked to a staff record |
| `gradingSystem()`, `examinationType()` | A grading system with bands, and an examination type |
| `makeExamination()` | An examination from 22 March to 2 April 2027 with two components (Class work 40/40, Examination 100/60) |
| `academicSettings()` | Changes Settings → Academic policies or Attendance |

| Test file | What it covers |
|---|---|
| `AttendanceTest` | One register per class and day with every student marked; school days inside a term only (no future dates, no closures); students on the register of the class they were in that day; teachers limited to their classes; corrections with a reason and history; summaries per student and class; staff attendance once per person and day, separate from employment status |
| `ExaminationsTest` | Examinations inside a term with weights adding to 100 that change only in draft; papers without double-booking; marks within the maximum, revisions and corrections; weighted results with absence, exemption, missing marks and exact decimals; publication with the school's own grades; scores outside the scale refused; frozen report cards, withdrawal and versions; published results only, and only a teacher's classes |
| `PromotionTest` | The preview by class level with graduation from the final class; promote, repeat and graduate in one batch with history and unchanged capacity; nothing saved when any student fails; only the school's own enrolments and classes |
| `TimetableAndCalendarTest` | Periods in time order without overlaps; class, stream, teacher and room clashes refused with a reason; teaching assignments with history and reassignment; calendar events, closures and the dashboard feed; years and terms in use cannot be deleted |
| `AcademicHttpTest` | Every Phase 10 page rendered for a school leader from real records, plus the report card PDF; another school's records give 404 for GET, PUT, POST and DELETE; a teacher limited to their classes and subjects with unpublished results hidden; promotion preview and confirmation over HTTP; the JSON clash check, deleting only unused planned years, and the academic policy settings; the dashboard's current year, term, registers and coming dates; a teacher of one stream listing only that stream's registers. Phase 10.1 adds:<br>- an administrator inviting a teacher who then enters marks only for their own subject;<br>- examinations, marks, draft report cards, remarks and publication refused to a School Administrator;<br>- a stream teacher limited to their stream's report cards (list, page, PDF and remarks by the other stream's card id, draft and published), registers and dashboard figures |

Phase 10 also updated earlier tests. The schema test expects the Phase 10 tables and columns. `tests/Pest.php` loads
the new helpers.
