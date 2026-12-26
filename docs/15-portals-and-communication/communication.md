# Communication

## Channels

| Channel | Phase 12 behaviour |
|---|---|
| In the app (`in_app`) | Stored at once in `notifications` (with `school_id`) through `SchoolNotice` and `SchoolDatabaseChannel`; works without a queue worker. Delivery row recorded as `sent`. |
| Email (`email`) | Queued (`SchoolEmail`, `ShouldQueue`, dispatched after the surrounding transaction commits). Delivery row `queued` until the mailer accepts the message, then `sent`; `failed` when the retries run out. A member without a usable address is `skipped`. |
| SMS (`sms`) | Phase 12: integration point only. **Phase 13:** sent through the SMS layer and charged to the wallet; `sms_unavailable` when the school cannot send; not used by announcements (bulk SMS instead). See [docs/16](../16-sms-storage-and-addons/sending-and-delivery.md). |

All messages go through `SchoolNotifier::send(OutgoingMessage, recipients, render)`:

1. The recipient must be an active account; callers pass active members of the current school only
   (`PortalRecipients`, `AudienceResolver`).
2. The channels are what the school's notification settings allow for the category (and, for messages to guardians,
   the school's parent channels), minus what the member switched off, plus the mandatory channels.
3. A `notification_deliveries` row is **claimed before anything is sent**. With a dedupe key, the unique index
   `(school_id, dedupe_key, user_id, channel)` refuses a second claim, so retries, double clicks and repeated events
   never send twice.
4. The message is rendered per recipient by the caller (templates, see below).

## Notification centre

`/school/notifications` and `/portal/notifications` (same controller, `NotificationCenter`):

- the member's notices **in the current school only** (`notifications.school_id`), newest first, 20 per page;
- filter all/unread and by category; mark one read (optionally opening its link); mark all read;
- links are kept only if they are paths inside the school's own site (`/school…` or `/portal…`); anything else is
  dropped when shown;
- the bell menu in the header shows the unread count and the six latest, plus unread announcements.

Platform notifications (`PlatformAlert`) have no school and appear only in the platform area, which filters by type;
school notices never appear there.

## Announcements

Written under **Communication → Send announcements** (`/school/communication/announcements`) and read under
**Announcements** (`/school/announcements` or `/portal/announcements`).

| Action | Permission | Rules |
|---|---|---|
| Create, edit, delete a draft, preview | `announcements.manage` | Title, plain-text body (line breaks kept, no HTML), category (general, academic, examination, event, finance), important flag, "also send by email", audiences, optional classes/streams. Only drafts and scheduled announcements can be edited; only drafts deleted. |
| Publish now, schedule, unschedule, archive | `announcements.publish` | Scheduling needs a time more than a minute ahead. Archiving hides a published announcement from its recipients. |

**Audiences** (`AnnouncementAudience`): everyone, staff, teachers, parents, students. Classes and streams narrow
teachers (class/stream teachers and open teaching assignments there), parents (guardian accounts of current students
there) and students (current students there); staff and everyone are never narrowed. `AudienceResolver` works out the
accounts **on the server from the school's own records**: the browser only chooses groups and class ids, and a class
or stream of another school, an unknown audience, or classes with only staff chosen are refused with a validation
error. A `school_id` in the request is ignored.

**Publishing** writes one `announcement_recipients` row per recipient (with the reason) in the same transaction as the
status change, so the announcement is in each recipient's inbox immediately, even without a queue worker. Then
`DeliverAnnouncement` (queued, tenant-aware, after commit) sends the in-app notice, and the email when asked, with the
dedupe key `announcement:{id}`. Only recipients can open an announcement; everyone else gets 404, so a staff-only
announcement is never visible to parents or students.

**Scheduling.** `php artisan announcements:publish-due` (scheduled every minute in `routes/console.php`) publishes due
announcements school by school, inside each school's context. If the person who scheduled it can no longer publish, it
goes back to draft (audited) instead of being sent.

## Automatic messages

| Event | Hook (existing service) | Recipients | Category | Dedupe key |
|---|---|---|---|---|
| Fee payment recorded (not a store sale) | `FeePaymentService::receive` | Guardians with `receives_financial` | Payments | `payment:{id}` |
| Student marked absent | `StudentAttendanceService::record` | Guardians with `receives_academic`; only when the school turns attendance alerts on | Attendance | `absence:{session}:{student}` |
| Student admitted | `EnrolmentService::enrolLocked` (not for returning students) | Guardians with `receives_academic` | Academic | per enrolment |
| Results published | `ResultPublicationService::publish` → `NotifyResultsPublished` job | Guardians with `receives_academic` and the student's own account | Academic | per publication |
| Fee reminder | **Send reminder** on a student account (`finance.invoices.manage`) | Guardians with `receives_financial` | Fees | `fee-reminder:{student}:{date}` — at most one a day |

Each hook runs **after the surrounding transaction commits** (`FamilyMessages::afterCommit`), inside the school it was
captured in; a failure is reported and never undoes the payment, register or publication. Only guardians whose record
is linked to an active portal account receive anything. Fee reminders are refused when nothing is owed or no guardian
can receive them, and each is audited (`fees.reminder_sent` with counts only).

## Preferences

`/school/account` and `/portal/account` show the member's categories, with one switch per channel:

| Category | Who sees it | Mandatory |
|---|---|---|
| School announcements | everyone | — |
| Academic notices | parents, students | — |
| Attendance alerts | parents | — |
| Fee reminders | parents | — |
| Payment confirmations | parents | In the app (always shown there) |
| Account and security | everyone | In the app and email; not configurable |

A mandatory channel cannot be switched off (validation error); a category the member does not receive cannot be set.
Absent rows mean "on". Preferences are per school. Changes are audited (`communication.preferences_updated`, which
channel changed, not message content). The school's own settings (Settings → Notifications) still decide which
channels exist at all.

The same page lets a member change their name and password (current password required; session regenerated; audited
`account.password_changed`) and, for parents, their contact details on the guardian record.

## Message templates

**Communication → Message templates** (`communication.templates.manage`). Ten keys (`TemplateKey`): student admission,
parent invitation, student invitation, staff invitation, attendance alert, fee reminder, payment confirmation,
examination announcement, result publication, general announcement. Each school can replace the standard subject and
body and go back to the standard wording; Royal Academy's change never affects Bright Future.

Templates are **plain text with placeholders** such as `{{ student_name }}` from a fixed list per key. Saving refuses
HTML tags, `{!! !!}`, `{{{`, `@php`, `<?`, unknown placeholders and malformed braces. Rendering replaces known
placeholders with values computed by the application and removes anything else; **nothing in a template is ever
executed or evaluated**. Changes are audited (`communication.template_updated` with the changed fields,
`communication.template_reset`). The edit page previews the text with sample values.

## Delivery log

**Communication → Delivery log** (`communication.deliveries.view`): every message per person and channel with status,
attempts, the last error, and queued/sent/failed times, filterable by status and channel, with counts for the last 30
days. It shows the subject, never the body. An email is shown as sent only after the mail transport accepted it;
acceptance by the transport is not proof of arrival in the recipient's mailbox.
