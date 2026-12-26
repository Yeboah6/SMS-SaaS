# Security and permissions (Phase 12)

## New permissions

Four school permissions (96 school and 118 permissions in total after Phase 12). `php artisan access:sync` adds them
to every school's roles.

| Permission | Allows |
|---|---|
| `announcements.manage` | Write, edit, preview and delete draft announcements |
| `announcements.publish` | Publish, schedule, unschedule and archive announcements |
| `communication.templates.manage` | Change the school's message templates and reset them |
| `communication.deliveries.view` | Read the delivery log |

| Role | Phase 12 permissions |
|---|---|
| Proprietor, Headteacher | All four (they hold every school permission) |
| School Administrator | All four |
| Assistant Headteacher | `announcements.manage`, `announcements.publish` |
| Every other role | None |

No other role gained a permission. In particular:

- The School Administrator still has no `marks.enter`, `report_cards.remark` or `results.publish` (Phase 10.1).
- The Accountant still has no `finance.expenses.approve` or `finance.discounts.approve`; the Bursar still has no
  refund or reversal permission (Phase 11/11.1).
- Teacher, Parent, Student and Non-teaching Staff still hold only what they held; the portals use `portal.access`,
  which they already had.
- Reading one's own announcements, notifications and account needs only membership: each page shows the member's own
  items in the current school.

## How access is decided

| Area | Check |
|---|---|
| Every `/school` and `/portal` route | `tenant.school`, `auth`, `account.active`, `school.member` (unchanged) |
| Portal routes | `can:portal.access`, then the record must be the member's own: `PortalAccess::child()` (guardian link), `PortalAccess::student()` (own record), `PortalAccess::isTeacher()` and `TeacherScope` (own classes). Anything else is 404. |
| Student records in `/school` | `can:students.view` plus `student.reach` (`StudentReach`): portal members without `school.dashboard.view` or `academics.all_classes` reach only the students of their own classes |
| Documents (report cards, receipts, invoices) | Looked up among the resolved student's own records; report cards published only; invoices not cancelled; store-sale receipts excluded |
| Announcements | Recipients only (`announcement_recipients`), published only |
| Notifications | `notifiable` = the member and `school_id` = the current school |
| Communication administration | `can:announcements.*`, `can:communication.*` on the routes, and the services authorize again |
| Fee reminder | `can:finance.invoices.manage`, rate-limited, and the service authorizes again |
| Portal invitation | `can:parents.manage_relationships` / `can:students.update` on the route, and the service also requires `users.manage` |

Permissions are always checked against the current school's team (Spatie `school_id`). `SchoolContext::runAs()` sets
the team and the services do not reuse role relations loaded under another school; invitation acceptance unsets the
`roles` relation before assigning the portal role.

Nothing confidential is placed in shared Inertia props: `schoolNotifications` carries notice titles and short bodies of
the member's own notices, and `portal` carries personas and children's first names for the menu. Student pages in the
portals never include medical or support information, staff notes, guardian details of other people, or unpublished
results. Notification bodies contain what the template renders (names, amounts, dates), never passwords, tokens or
payment credentials.

## Tenant isolation

- Every new table has `school_id` and `BelongsToSchool`; composite foreign keys tie targets, recipients and invitation
  records to rows of the same school.
- `notifications.school_id` separates the notification centres of an account that belongs to several schools.
- Audiences, recipients and template values are resolved on the server from the current school's records; ids from
  the browser are only accepted after they are found in this school.
- Queued jobs carry their school and restore it on the worker (see [operations.md](operations.md)).
- `announcements:publish-due` runs each school inside its own context.

## Audit events

| Action | Recorded by |
|---|---|
| `announcement.created`, `.updated`, `.published`, `.scheduled`, `.unscheduled`, `.archived`, `.deleted`, `.schedule_cancelled` | `AnnouncementService` (audiences and counts, not the body) |
| `communication.template_updated`, `communication.template_reset` | `CommunicationTemplates` (changed fields) |
| `communication.preferences_updated` | `NotificationPreferences` (which category/channel changed) |
| `account.password_changed` | `AccountController` (no values) |
| `guardians.contact_updated` | `AccountController` (field names only, by the guardian) |
| `guardians.portal_invited`, `.portal_linked`, `.portal_unlinked`; `students.portal_invited`, `.portal_linked`, `.portal_unlinked` | `InvitationService` (email address on the record; never the token) |
| `fees.reminder_sent` | `FamilyMessages` (counts only) |
| `invitation.created` | Existing event; metadata now includes `purpose` |

`AuditLogger` still redacts keys containing password, token, secret, hash or authorization.

## The twelve mandatory security tests

| # | Requirement | Test |
|---|---|---|
| 1 | Parent A cannot access Parent B's children | `Portal/ParentPortalTest` — "never lets parent A reach parent B's child, by URL, record id or document id" |
| 2 | A student cannot see another student's records | `Portal/TeacherAndStudentPortalTest` — "shows a student only their own record…" |
| 3 | A teacher cannot reach unauthorized classes | `Portal/TeacherAndStudentPortalTest` — "keeps a teacher inside their own classes and streams" |
| 4 | A teacher cannot see unpublished results | `Portal/TeacherAndStudentPortalTest` — "hides unpublished results from teachers…" |
| 5 | An accountant cannot perform unauthorized approvals or refunds | `Portal/PortalSecurityTest` — "gives the accountant a finance workspace without approval rights…" |
| 6 | The School Admin gets no academic permissions through navigation | `Portal/PortalSecurityTest` — "builds the school administrator dashboard… without academic permissions" |
| 7 | One school's announcements and notifications are not visible in another | `Communication/AnnouncementsTest` — "keeps announcements inside their own school"; `Communication/NotificationCentreTest` — "keeps one account's schools apart…" |
| 8 | Multi-membership accounts use the correct school context | `Communication/NotificationCentreTest` — "keeps one account's schools apart: notices, children, roles and the shared props" |
| 9 | Queued notifications keep the tenant context | `Communication/DeliveryAndPreferencesTest` — "sends queued email inside the school it was written in…" |
| 10 | Platform and school users stay separated | `Portal/PortalSecurityTest` — "keeps platform and school users apart" |
| 11 | Direct URLs enforce the same permissions as navigation | `Portal/PortalSecurityTest` — "enforces the same permissions on direct URLs as in the navigation" |
| 12 | Recipient targeting is validated server-side | `Communication/AnnouncementsTest` — "validates the audience on the server, whatever the browser sends" |
