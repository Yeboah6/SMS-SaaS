# Portals and dashboards

## Who lands where

After signing in, every member goes to `/school` (unchanged from earlier phases). `School\DashboardController` then
decides:

| The member holds | Result |
|---|---|
| `school.dashboard.view` | The school dashboard. Finance-only staff (Accountant, Bursar) see a "finance workspace" link at the top (`PortalAccess::financeFocused()`). |
| `portal.access` but not `school.dashboard.view` (Teacher, Class Teacher, Subject Teacher, Non-teaching Staff, Parent, Student) | Redirect to `/portal` |
| neither | 403, as before |

The permission check is the controller's own (the route no longer has `can:school.dashboard.view`), so the decision is
made once and every outcome is covered by tests. A user who belongs to several schools gets this decision per school,
from that school's roles.

`HandleInertiaRequests` shares two props in a school context: `schoolNotifications` (unread count, latest six, unread
announcements, and whether links point to `/school` or `/portal`) and `portal` (the member's personas in this school —
teacher, parent, student — and the first names of their linked children, for the portal menu). Neither contains record
details beyond names; both are computed for the current school only.

## School administration dashboard (`/school`)

`SchoolDashboardSummary` adds these panels to the existing Phase 8–10 dashboard. Each is built only when the member
holds the permission that already lets them see the underlying records; no permission was added to make a panel
appear.

| Panel | Permission | Contents |
|---|---|---|
| Students | `students.view` | Students on roll (excluding applicants), active, applicants |
| Staff | `staff.view` or `teachers.view` | Employed teachers; all employed staff with `staff.view` |
| Classes | `classes.view` | Active classes and their streams |
| Staff attendance | `staff_attendance.view` | Present, absent, recorded today |
| School fees | `finance.view` | Outstanding on open invoices, open and overdue invoices, collected this month and today (net of refunds and reversals, via `FinanceReports::collected`) |
| Recent activity | `users.manage` or `school.settings.manage` | Last eight audit actions with actor and time, never their metadata |
| Announcements | any member | The four latest announcements the member received |

Today's student attendance, the current year and term and the next 30 days of the calendar (including examinations)
were already on the dashboard (Phase 10). The School Administrator role still has **no** `marks.enter`,
`report_cards.remark` or `results.publish` (Phase 10.1 preserved).

## Finance workspace (`/school/finance`)

The Phase 11 finance dashboard, with additions in `FinanceDashboard`:

| Addition | Permission | Contents |
|---|---|---|
| Invoice status | `finance.view` | Unpaid, part-paid and paid invoices of the period |
| Expenses | `finance.expenses.view` | Awaiting approval (count, amount) and approved in the period |
| Refunds completed | `finance.payments.view` | Completed refunds in the period; refunds awaiting the provider stay separate (Phase 11.1) |
| Recent finance activity | `finance.reports.view` | Last eight `finance.*` audit actions, without metadata |
| Report shortcuts | `finance.reports.view` | Daily collection, outstanding fees, payment history, income and expenditure |

Nothing here approves anything. The Accountant still cannot approve discounts, scholarship awards or expenses, and the
Bursar still cannot refund or reverse. A **Send reminder** button on a student account (`finance.invoices.manage`)
sends a fee reminder to the guardians who receive financial messages (see [communication.md](communication.md)).

## Teacher portal (`/portal`, `/portal/teaching/*`)

For members whose account is linked to an active teaching staff record (`PortalAccess::isTeacher`). What a teacher
reaches comes from `TeacherScope`: classes where they are class teacher, streams where they are stream teacher, and
open teaching assignments (class or stream, with subject).

| Route | Contents |
|---|---|
| `GET /portal` | Profile (staff ID, name, job title, department, contact, qualifications, specialisations, employment), classes and subjects, today's lessons, attendance tasks (registers still to take today, linking to the existing register), papers waiting for marks (linking to the existing marks page), upcoming examination papers, announcements, notifications, upcoming events |
| `GET /portal/teaching` | Classes with subjects and student counts |
| `GET /portal/teaching/classes/{class}?stream=` | The students of one class or stream the teacher covers; any other class or stream is 404 |
| `GET /portal/teaching/timetable` | The teacher's own lessons this term, weekly grid and daily view |

The staff ID and internal identity are read, never regenerated. Results are reached through the existing Phase 10
pages, which already show published results only and only for covered classes.

**Student records follow the same rule.** `App\Services\Academic\StudentReach` limits portal members (holders of
`portal.access`: the Teacher, Class Teacher and Subject Teacher roles, or a school's own role that includes it) who
hold neither `academics.all_classes` nor `school.dashboard.view` to students whose current enrolment is in a class or
stream they cover. Without a teaching staff record they reach no student. Other holders of `students.view`, including
office roles a school creates without portal access, still see every student:

- `StudentDirectory::query()` (the student list and its export) filters by it;
- the `student.reach` middleware (`EnsureStudentInReach`) returns 404 for `/school/students/{student}`, its photo,
  notes, documents and guardians routes.

Before Phase 12 a teacher holding `students.view` could open any student of the school. The older tests that relied on
that were updated (see [testing.md](testing.md)).

## Parent portal (`/portal`, `/portal/children/*`)

A parent is a member whose account is linked to a **guardian record** (`guardians.user_id`). Their children are the
students linked to that guardian in the current school (`guardian_student`), any number of them, including former
students. Everything is looked up through `PortalAccess::child($user, $publicId)`, which returns 404 unless the
student is one of the guardian's own.

| Route | Contents |
|---|---|
| `GET /portal` | A card per child: class, attendance this term, balance, next examinations |
| `GET /portal/children/{student}?tab=` | Tabs: overview, attendance (term summary and recent marks, no staff remarks), results (published only, positions only if the school's policy shows them), report cards (published only), timetable, fees (invoices, payments, balance, online payment) |
| `GET /portal/children/{student}/report-cards/{card}` | PDF of a **published** report card of that child |
| `GET /portal/children/{student}/receipts/{payment}` | PDF receipt of a payment of that child (store sales excluded) |
| `GET /portal/children/{student}/invoices/{invoice}` | PDF of a non-cancelled invoice of that child |
| `POST /portal/children/{student}/payments` | Starts a provider-hosted checkout (`FeeCheckoutService::startForGuardian`) |
| `GET /portal/payments/{checkout}`, `/return`, `POST /refresh` | Only for checkouts this account started, for a child still linked to it |

Each document is looked up among the child's own records, so another family's document id is 404 even inside one's
own child's URL. **Online payment** uses the Phase 7/11 flow unchanged: the provider's hosted page, and the payment is
recorded only after server-side verification with the provider (webhook, return or refresh). The portal never marks a
payment as paid. School fees never touch SaaS subscriptions, platform invoices or SMS wallets.

Parents change their own contact details (`PUT /portal/account/contact`: phone, alternative phone, address, city,
preferred contact method) and their preferences. They cannot change which children they are linked to; that stays with
staff holding `parents.manage_relationships`.

### How a guardian becomes a parent account

Accounts are **never** created automatically, and a record is **never** linked because an email address or phone
number matches. On the guardian's (or student's) page, a member with `users.manage` **and**
`parents.manage_relationships` (`students.update` for students) presses **Invite to the portal**:

1. `InvitationService::invitePortal()` requires a valid email address on the record, an unlinked record, at least one
   linked child (guardians) or an enrolled student (students), and the school's Parent or Student role.
2. A `school_invitations` row with `purpose` `guardian_portal`/`student_portal` and the record id is created; the
   email goes to **the address on the record**, never to one typed in the request. Earlier pending invitations for the
   same record are revoked.
3. On acceptance, `linkPortalRecord()` locks the record and links it only if it is still unlinked and its email still
   equals the invitation's address. A changed address, a record linked meanwhile, or a student no longer enrolled
   refuses the acceptance and nothing is created (the whole acceptance is one transaction).
4. **Remove portal access** unlinks the record, revokes pending invitations and removes the Parent/Student role in this
   school. The account and its other roles stay.

Every step is audited (`guardians.portal_invited`, `guardians.portal_linked`, `guardians.portal_unlinked` and the
`students.*` equivalents). Tokens are stored hashed and never logged.

## Student portal (`/portal/my/*`)

A student is a member whose account is linked to their own student record (`students.user_id`), through the same
invitation flow. `GET /portal/my` shows the same tabs as a parent's child view for the student's own record only. It
never includes staff notes, guardian details, medical or support information, or unpublished results.

Fees (tab and PDFs) appear only when the school turns on **Show fees to students** (finance settings,
`show_fees_to_students`, default off); otherwise those routes are 404.

## Pages

| Page | Path |
|---|---|
| Portal home | `resources/js/pages/portal/home.jsx` |
| Child, own record | `pages/portal/children/show.jsx`, `pages/portal/my/show.jsx` (shared `components/portal/learner-view.jsx`) |
| Teaching | `pages/portal/teaching/classes.jsx`, `class.jsx`, `timetable.jsx` (shared `components/portal/timetable-grid.jsx`) |
| Payment status | `pages/portal/payments/show.jsx` |
| Portal access card | `components/people/portal-access-card.jsx` on `pages/school/parents/show.jsx` and `pages/school/students/show.jsx` |
| Dashboards | `pages/school/dashboard.jsx`, `pages/school/finance/dashboard.jsx` |

The portal menu (`portalNavigationFor()` in `resources/js/constants/navigation.js`) shows Home, the teaching links for
teachers, one link per child for parents, My record for students, then Messages and Account. Menus are a convenience:
every route checks again on the server.
