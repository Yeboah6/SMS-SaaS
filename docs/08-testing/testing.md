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

## Phase 11 finance and inventory tests (Pest, `tests/Feature/Finance`, `tests/Feature/Inventory`)

Helpers in `tests/Helpers/Finance.php`:

| Helper | What it sets up |
|---|---|
| `financeSchools()` | The Phase 9 `peopleSchools()` pair on 15 January 2027 with three terms each; a Proprietor for each school; Basic 1 (streams A and B) and Basic 2 at Bright Future; four enrolled students (Ama and Kofi in Basic 1 A and B, Yaw in Basic 2, Esi at Royal); a Tuition fee category in each school |
| `feeCategory()`, `feeStructure()` | A fee category; a fee structure (default: mandatory, every term, 500.00, all classes, due in 14 days), activated unless asked for a draft |
| `billTerm()`, `invoiceOf()` | Invoice generation for a term; a student's latest invoice |
| `paymentMethod()`, `payFees()` | A payment method of a type; a counter payment through `FeePaymentService` |
| `financePolicy()` | Changes the finance policy (credit sales, default due days) |
| `inventoryItem()`, `receiveStock()`, `stockOf()` | An item; a purchase created and received; the quantity on hand |

| Test file | What it covers |
|---|---|
| `FeeSetupAndInvoicingTest` | Category names and codes unique per school; structure validation; overlapping mandatory fees refused at activation; billing by class, stream or student, once per fee and period; optional fees only for assigned students; the billing-key unique index refusing a duplicate even when two runs race; cancellation with a reason and re-billing; additional invoices; overdue status; billed structures locked |
| `FeePaymentsTest` | Part and full payment; oldest-due-first and chosen allocation; overpayment, over-allocation and duplicate allocation refused; HTTP validation and unique transaction references; reversal with a reason; partial and full refunds; the account summary, the statement and the invoices agreeing after payments, a refund and a reversal; pages and receipt and statement PDFs; no route edits or deletes a payment; the account kept after a student leaves or changes class |
| `ReductionsTest` | Discounts applied only after someone else approves; an approver's own request left pending until another approver decides (Phase 11.1); class discounts; reductions capped so no line goes below zero; a fixed discount used once per invoice; scholarships per student and period with approval and revocation; rejection needs a note; discounts hidden from roles without the permission |
| `OnlineFeePaymentsTest` | Provider faked with `Http::fake`. Online payment offered only with a linked subaccount; the initialize call carries the subaccount, reference, amount and `school_fee` purpose; two webhooks, the return page and `school-fees:process` record one payment and one webhook event; SaaS payments, invoices, SMS wallet transactions and the subscription period unchanged; a browser `?status=success` ignored; an amount mismatch held for review; online payments refunded, not reversed; another school gets 404 |
| `ExpensesAndReportsTest` | Expenses approved by someone else, locked once approved, voided with a reason, audited; filters; documents stored privately and downloaded only by finance staff; report figures (collection rate, outstanding, class summary, payment history, income and expenditure, daily collection) checked against hand-worked numbers; the dashboard from real records with no SaaS revenue; every report page |
| `FinanceAuthorizationTest` | Role defaults (School Administrator `finance.view` only; teachers none); HTTP enforcement per role; service-level checks; another school's records 404 for every kind of record; a browser `school_id` ignored; audit entries with the actor and no secrets |
| `InventoryTest` | Default categories; SKU unique per school; no direct quantity edits; stock only on receipt, at weighted average cost (100 at 3.00 + 50 at 3.60 = 3.2000, value 480.00); draft cancellation; a received purchase recorded as an expense; adjustments with permission, direction, reason, before and after, audit, and no edit or delete route; a sale invoicing the account and receipting the payment; overselling refused; credit only when allowed; voiding; row locks (`FOR UPDATE` seen in the query log) and the unsigned column refusing negative stock; reports; pages; another school's records 404 |

Phase 11 also updated three earlier tests, each for a reason set out in a comment:

- `tests/Feature/Schema/MigrationsTest.php` expects the 25 Phase 11 tables. `fee_invoices`, `fee_payments` and
  `expenses` came off the "future-phase tables" list because this phase builds them. In their place the test now refuses
  the designed names the phase replaced (`payment_allocations`, `payment_receipts`, `books`, `book_stock` and others),
  so no competing table can appear. The no-library test checks five more library table names.
- `tests/Feature/Subscriptions/SubscriptionSecurityTest.php` pins every route whose URI mentions payments and asks for
  new ones to be reviewed and added. The 13 school-fee payment routes were reviewed and added. None of them confirms a
  SaaS payment or touches a subscription.
- `tests/Feature/Access/RoleAssignmentPolicyTest.php`: the School Administrator can no longer give out the Inventory
  Officer role, whose new `inventory.*` permissions it does not hold. The test now also asserts that Inventory Officer
  and Accountant are not assignable by the administrator.

`tests/Pest.php` loads the new helpers and refreshes the database for the two new folders.

### Phase 11.1 (independent approval, provider refunds)

The helper `onlineFeePayment()` records an online fee payment exactly as a verified checkout does. The provider
verification itself is tested in `OnlineFeePaymentsTest`.

| Test file | What it covers |
|---|---|
| `IndependentApprovalTest` (new) | Nothing approved when recorded, by any role. The requester cannot approve or reject their own discount, award or expense, over HTTP or through the services, as Proprietor or as Headteacher; a different approver can. A request stays pending when its requester is the only approver. Anyone who changed a pending request cannot decide on it. Holders without the approval permission are refused (403), and another school's users get 404. Decided requests stay decided. The audit entries name the requester, approver, decision, time, note and reason. A scholarship's cover is fixed while awards are open |
| `ProviderRefundTest` (new) | A provider refund is recorded as awaiting the provider and changes no balance. The provider channel is for online payments only. Awaiting refunds are held against the payment, and a cash refund of an online payment completes at once. Confirmation needs `finance.payments.refund`, the payment's own school and URL, a valid provider reference and a valid completion date. A confirmation completes the refund exactly once (a duplicate confirmation, a reused reference or cancelling a completed refund is refused). Cancellation. Reports, the dashboard and the statement count only completed refunds before and after confirmation. Allocations, payment totals, summary, statement and invoices agree throughout |
| `OnlineFeePaymentsTest` (one test added) | End to end: a webhook-verified payment, a provider refund recorded with no provider call, confirmed with a reference; no SaaS payment, invoice, refund, wallet or subscription record changes |
| `InventoryTest` (one test added) | A received purchase's spending counted once, through its expense, only after approval. The linked expense keeps the purchase amount. The database refuses one expense on two purchases |

Phase 11.1 changed Phase 11 tests that described the removed behaviour. Each change is commented in the test:

- `ReductionsTest`: an approver's own discount stays pending until the Headteacher approves it. Discounts recorded by
  the Proprietor are approved by the Headteacher before billing.
- `ExpensesAndReportsTest`: the Proprietor's expenses are approved by the Headteacher (helper `approvedExpense()`)
  before they count.
- `InventoryTest`: a purchase's expense is pending after receipt, recorded by the receiver.

It also added the two reviewed refund routes (`refunds/{refund}/confirm` and `/cancel`) to the pinned list in
`SubscriptionSecurityTest`, with a comment.

## Phase 12 portals and communication tests (Pest, `tests/Feature/Portal`, `tests/Feature/Communication`)

Helpers in `tests/Helpers/Portal.php`:

| Helper | What it sets up |
|---|---|
| `portalSchools()` | The Phase 11 `financeSchools()` fixture plus Akosua (guardian of Ama and Yaw) and Kwame (guardian of Kofi), each with a parent account (`parentA`, `parentB`) |
| `guardianOf()` | A guardian record linked to students, receiving academic and financial messages unless told otherwise |
| `parentAccount()`, `studentAccount()` | A Parent or Student member whose account the guardian or student record points to, as an accepted portal invitation leaves it |
| `markedExamination()` | An examination for one class with Mathematics, marks entered and submitted for every student, ready to publish |
| `teacherOf()` | A teacher account whose staff record is class (or stream) teacher of the student's class, enrolling the student first if needed: the only kind of teacher who reaches a student under Phase 12 |

| Test file | What it covers |
|---|---|
| `ParentPortalTest` (7) | Every linked child and nobody else's; parent A refused parent B's child by URL and tab, parent B's receipt and invoice ids (also through parent A's own child), another school's child, an online payment for parent B's child, and the `/school` pages (security test 1); access lost as soon as the link is removed; published results and report cards only; invoices, payments and online payment started only through the provider-hosted checkout (provider faked); payment confirmation sent once to the financial guardians of the paying school; parents edit their own contact details, not the links |
| `TeacherAndStudentPortalTest` (4) | Teachers sent from `/school` to the portal, which shows their own profile (staff number unchanged) and classes; the timetable page opens; a teacher kept inside their own classes and streams in the portal and in `/school` (security test 3); no unpublished results, and no other class's published results (security test 4); a student sees only their own record, without staff notes, guardians or another student's documents, and fees only when the school allows it (security test 2) |
| `PortalSecurityTest` (6) | The School Administrator dashboard from real records with no `marks.enter`, `report_cards.remark` or `results.publish`, and the marks and publish URLs still 403 (security test 6); the accountant's workspace without approval rights, the bursar restricted, Phase 11.1 refund rules kept (security test 5); direct URLs refused like the navigation (security test 11); platform and school users kept apart (security test 10); portal invitations link only the record they were sent for, to the address on the record; refusals without permission, email or child |
| `NotificationCentreTest` (4) | List, unread filter, open (link) and mark one read, mark all read; a link outside the school's own site never offered; nobody else's notices; one account's schools kept apart for notices, children, roles and shared props (security tests 7 and 8); subscription alerts only to the school's own members |
| `AnnouncementsTest` (4) | Write, preview, publish and archive for one class stream, with audit entries; audiences validated on the server whatever the browser sends (security test 12); announcements kept in their own school (security test 7); a scheduled announcement published once when due |
| `DeliveryAndPreferencesTest` (7) | Queued email run through the job's middleware inside the school it was written in, recorded as sent only after the mailer accepted it (security test 9); a failing transport recorded as failed, never sent; one delivery per person and channel however often an event repeats; member preferences applied, mandatory categories cannot be switched off; fee reminders once a day to financial guardians, with an audit entry; absence alerts only when the school turns them on; templates plain text with known placeholders, per school, audited |

Phase 12 also changed six earlier test files, each for a reason set out in a comment:

- `tests/Feature/People/StudentRecordsTest.php`: teachers now reach only the students of their own classes. The
  sensitive-details test uses an admissions officer (who sees every student but not sensitive details) instead of a
  teacher. The teacher test now expects an empty list and a 404 until the teacher is given the class, and then the
  student.
- `tests/Feature/People/NotesAndDocumentsTest.php` (four tests) and `tests/Feature/People/GuardiansTest.php` (one
  test): the teacher is now a teacher of the student's class (`teacherOf()`), because a teacher of no class reaches no
  student. All assertions are kept; one more checks that a teacher of no class gets 404.
- `tests/Feature/Access/MembershipTest.php`: a parent opening `/school` is sent to the portal instead of a 403 page.
  The test adds that `/school/students` is still 403.
- `tests/Feature/Subscriptions/SubscriptionSecurityTest.php`: the six parent-portal routes whose addresses mention
  payments were reviewed and added to the pinned list. They start a provider-hosted school-fee checkout, ask the provider
  about it, or download the member's own receipt; none marks anything paid or touches a SaaS payment.
- `tests/Feature/Schema/MigrationsTest.php`: expects the six Phase 12 tables, checks them in the rollback test, and
  refuses competing names (`message_templates`, `email_logs`, `sms_messages` and others).

`tests/Pest.php` loads the new helpers and refreshes the database for the two new folders.

## Phase 13 SMS, storage and add-on tests (Pest, `tests/Feature/Sms`, `tests/Feature/Storage`)

Ten new test files (57 tests) plus `tests/js/sms.test.js` (4 Vitest tests); the list, what is mocked and what is not,
and the three earlier test files changed are in
[docs/16-sms-storage-and-addons/testing.md](../16-sms-storage-and-addons/testing.md). All SMS tests use the `fake`
adapter only: **no SMS provider exists and no real SMS was sent.** Helpers are in `tests/Helpers/Sms.php`.

### Phase 13.1 (confirmed commercial policies)

Included SMS credits now expire at term end by default, and storage that is not configured refuses uploads (never
unlimited). Tests that relied on the old defaults were adjusted, and new tests were added for expiry after the end
date, the daily schedule, two schools, unconfigured storage, trials, add-ons and access to existing files. The list
and the reasons are in [docs/16-sms-storage-and-addons/testing.md](../16-sms-storage-and-addons/testing.md#phase-131-changes-to-tests).
Shared fixture: `peopleSchools()` gives subscribed schools 100 MB of negotiated storage (`setStorage()`).
Full suite after 13.1: 806 tests, 805 passed, 1 failed (8,453 assertions). The failure is a random fixture in
`Platform/SchoolManagementTest` that predates Phase 13 ("Zebra Academy" gets a random school type and is public 1 time
in 4). That fixture was then fixed (Zebra Academy is `private`, assertions unchanged) and the file passes on its
own (24 tests); the full suite was not run again. Details in the Phase 13 testing page.

## Phase 14 reports, analytics and audit tests (Pest, `tests/Feature/Reports`, `tests/Feature/Audit`, `tests/Feature/Platform`)

Three new test files (32 tests): `Reports/ReportWorkspaceTest` (15: directory and permissions per role, every report,
cross-school filter ids, teacher scope through a custom role, attendance rates, grading and rankings, refunds awaiting
the provider, SMS credits and unconfigured storage, no contact details, pagination, CSV/XLSX/PDF exports and their
audit entries, constant query counts), `Audit/SchoolAuditTest` (7: own school only, gated categories, secrets and
message contents left out, browser and sign-ins, immutability, filters, export) and
`Platform/PlatformAnalyticsTest` (10: MRR and ARR, add-ons, collections less processed refunds, no school-fee
tables, revenue permission, counts-only usage, dashboard, exports, activity-log export, constant query counts).
`Feature/Reports` and `Feature/Audit` were added to the `RefreshDatabase` folders in `tests/Pest.php`. Two earlier
tests were changed: `Platform/SchoolManagementTest` (the dashboard's revenue and student placeholders are now real
figures) and `Schema/MigrationsTest` (checks the new `user_agent` columns after re-migrating). Details, results and
what was not verified are in [docs/17-reports-analytics-audit/testing.md](../17-reports-analytics-audit/testing.md).
No payment provider, SMS provider or browser was used. **The full suite was not run for Phase 14** (risk-based
testing policy adopted 2026-12-27: the complete suite is kept for major architectural, authentication, authorization
or tenancy changes, major cross-module integrations, Phase 15 and pre-production); the focused and regression runs
and their exact counts (50 files, 467 tests, all passed, 5,655 assertions) are in the Phase 14 testing page.

### Phase 14.1 (reporting, export and audit corrections)

Four new test files (20 tests):
- `Reports/ReportPermissionsTest` (6): school and platform role matrices, view without export, custom roles, teacher
  scope, tenant-role isolation;
- `Reports/ReportCalculationsTest` (3): exact figures for fee categories, out of stock and category performance;
- `Reports/ExportIntegrityTest` (5): CSV, XLSX and PDF checked as files, isolation, authorization, the 5,000-row
  limit;
- `Audit/AuditProtectionTest` (6): bulk and single-entry writes refused, no write routes, a code scan for raw writes,
  database links.

They found one application bug, now fixed: `SpreadsheetReader` kept the quotes of a quoted first CSV cell after a
byte-order mark. Final focused runs covered 29 files: **320 tests, 320 passed, 0 failed, 0 errors, 4,127
assertions.** **The full suite was not run for Phase 14.1.** Details are in
[docs/17-reports-analytics-audit/testing.md](../17-reports-analytics-audit/testing.md#phase-141-corrections).


## Phase 15 testing and security hardening (Pest, `tests/Feature/Security`, `tests/Concurrency`)

Five new test files (25 tests):
- `Security/RouteAuthorizationInventoryTest` (5): every route's authorization, the CSRF group, the exact public routes,
  throttles, no file serving from the private disk;
- `Security/TenantIsolationInventoryTest` (6): every `school_id` table, foreign keys, fail-closed scoping of every
  scoped model, route-bound models, queued jobs, no cached tenant data;
- `Security/AuthAndHttpHardeningTest` (6): session fixation, password-reset enumeration and throttling, CSRF with the
  check switched on, cookies, security headers;
- `Security/QueryScalingTest` (1): list pages make the same number of queries for 3 rows or 12;
- `Finance/ApprovalRaceGuardsTest` (7): edits, voids and revocations after a decision are refused.

`tests/Concurrency/race.php` (driven by `run.sh`) is not part of the Pest suite: it starts independent PHP processes
against a `*_testing` database to race 11 operations. It found two defects that sequential tests could not show (an
approved expense or discount could be changed after approval; a revocation or void could be repeated), both fixed.
`Feature/Security` was added to the `RefreshDatabase` folders in `tests/Pest.php`. One existing assertion was
corrected after the full suite (P15-14): `Subscriptions/SubscriptionPagesTest` expected the platform dashboard's
`pending.revenue` placeholder, which Phase 14 replaced with real recurring revenue; it now checks the Phase 14
contract exactly (no `pending`; a trial adds nothing to `revenue`).

Focused and regression runs: 17/17 (1,091 assertions), 45/45 (1,031), 343/343 (3,715). Full suite (once, at the end,
2026-12-27 21:35 to 2026-12-28 06:32, 4 processes): 883 tests, 882 passed, 1 failed (11,223 assertions); the failure
was the stale assertion above. After the correction, a focused run of that file and the two dashboard test files
passed 45/45 (644 assertions); the full suite was not rerun. Details, the issue register and the concurrency results
are in [docs/18-testing-and-security](../18-testing-and-security/README.md).

## After Phase 15: pages that show first, and early loading (2026-12-28, at the user's request)

What changed is in [performance.md](../18-testing-and-security/performance.md#applied-on-2026-12-28-pages-show-first-and-load-their-slower-parts-afterwards).

- `Security/EarlyLoadingTest` (7):
  - the exact list of the 14 GET routes that refuse prefetches;
  - an announcement is marked read, onboarding progress recorded and a view of private school details audited only on
    a real visit, never on an Inertia or browser prefetch (409, with the page address for Inertia);
  - an ordinary page answers a prefetch with the usual permission checks;
  - the two dashboards send their slower data in a second request that passes the same checks;
  - the subscription page keeps its overview and plan actions in the first response; the platform page is unchanged.
- `tests/js/preloading.test.js` (12): every menu item names an existing page; hover prefetch only on five main links;
  idle preloading (order, once each, stop, Save-Data and 2G); the prefetch rules (cache emptied on form sends and on a
  change of member or school, no prefetch while a form is sent). `tests/js/layouts.test.jsx` gained one test: menu
  links carry their prefetch mode and cache time, and only the member's own menu pages are preloaded.
- Existing assertions on data that is now deferred load it the way the browser does (`loadDeferredProps`) and check
  the same values; each also checks that the data is not in the first response: `AcademicHttpTest` (the attendance
  and coming dates are now top-level `attendance` and `upcoming`), `PortalSecurityTest`, `ExpensesAndReportsTest`.

With the prefetch guard switched off, the three side-effect tests failed (200 instead of 409); with it on they pass.
Focused runs: 40/40 (1,528 assertions: the new file, the three adapted files and `SubscriptionPagesTest`), then
166/166 (3,045 assertions: announcements, notifications, onboarding, platform schools, checkout and billing returns,
online fee payments, every export, analytics and activity, subscription security, route isolation, foundation and the
`Feature/Security` inventories). Vitest 30/30. The menu's page names were also checked against what the server renders
for all 67 school and platform links. The full suite was not run (no full-suite criterion applies: no change to
authentication, authorization or tenancy).

## After Phase 15: validation messages name the field (2026-12-29)

`tests/Feature/Validation/FieldNamesTest.php` (13, in a new `Feature/Validation` folder in `tests/Pest.php`):

- names made from keys: `_id` and `_ids`, `is_`, abbreviations, nested settings, lists of values in the singular, and
  no row number for lists keyed by a student or staff id;
- Laravel's messages use the names, with the row number for lists filled in row by row ("The term 2 name field is
  required."), and a name a form gives itself still wins;
- a message written for a field is unchanged;
- real requests: the academic year form ("The term 2 name field is required.") and the platform schools list filter
  ("The selected sort direction is invalid.").

No existing assertion compared a message that changed (the only built-in message checked, "The guardian last name
field is required." in `ImportExportTest`, reads the same). The full suite was not run (no full-suite criterion applies).

## After Phase 15: field errors under the field, no browser bubbles (2026-12-29)

`tests/js/form-validity.test.js` (13): a required field left empty and an invalid email address get a message under
the field naming it, and the form is blocked; no check reaches the browser's pop-up (every `invalid` event is
cancelled); the first field with a problem is focused; editing a field removes its message and the next try shows it
again; a server error's `aria-invalid` and `aria-describedby` are kept; the message goes after a show-password
wrapper, takes its own row in a grid, and is shown once for a radio group (named from its legend); a required tick
box must be "accepted"; sending a form clears its messages; once uninstalled the browser reports the checks itself.
The wording of each check (required, URL, pattern with its hint, maximum, whole number and step, a date limit shown
as "1 Jan 2026", capitals kept, a page's own `setCustomValidity` message, "This field" when nothing names the field).
jsdom does not check `step`, so the browser's result is given in that test.

The look was checked on a standalone preview page (the built CSS and the real `form-validity.js`, sample fields in
the light and dark themes) rendered with headless Microsoft Edge: red outline, the warning sign clear of the select
arrow, the date picker and the show-password button, and the message under each field. The application's own pages
were not opened in a browser. Vitest 43/43; ESLint (no errors), Prettier and the build pass. No PHP changed.

