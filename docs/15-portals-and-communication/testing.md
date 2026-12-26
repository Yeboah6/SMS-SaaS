# Testing

## Running the tests

```bash
php artisan test tests/Feature/Portal tests/Feature/Communication   # Phase 12 only
php artisan test --parallel --processes=4                          # whole suite
npm test                                                           # Vitest
npm run lint                                                       # ESLint
```

The Pest suite runs against the MySQL database `sms_saas_testing` (`_test_1` to `_test_4` in parallel runs).

## Test files

`tests/Feature/Portal` (3 files, 17 tests) and `tests/Feature/Communication` (3 files, 15 tests): **32 new tests**,
with helpers in `tests/Helpers/Portal.php`. What each file covers is listed in
[the project testing guide](../08-testing/testing.md#phase-12-portals-and-communication-tests-pest-testsfeatureportal-testsfeaturecommunication),
and which test answers each of the twelve mandatory security requirements is in
[security-and-permissions.md](security-and-permissions.md#the-twelve-mandatory-security-tests).

The tests call the real services, controllers, middleware, jobs and database. Every portal is reached the way a
member reaches it: signed in, on the school's own host, through the routes and middleware. Records are created through
the existing services (guardians, enrolments, fees, payments, examinations, attendance), not inserted by hand.

How email and queues are tested:

- **Mail** uses Laravel's `array` transport, which keeps messages in memory. A test transport that always throws
  stands in for a mail server that refuses a message.
- **Queued email** is captured with `Queue::fake()`. The test then runs the captured job itself, through the job's own
  middleware, after the test has switched to a different school. This checks that the job restores the school it was
  written in. No queue worker process was run.
- **Online payment** from the parent portal uses the Phase 7/11 checkout with the provider faked (`Http::fake`).

## Earlier tests changed in Phase 12

Each change is explained in a comment in the test. No permission was widened and no assertion was removed to make a
test pass.

- `tests/Feature/People/StudentRecordsTest.php` (two tests). Phase 12 limits teachers to the students of their own
  classes, in `/school` as well as in the portal.
  - The sensitive-details test needed a viewer who can see the student but not the medical details. It now uses an
    admissions officer instead of a teacher, because the student (an applicant) is in no teacher's class.
  - The teacher test now expects an empty student list and a 404 on the student. It then makes the teacher the
    class teacher and expects one student and a 200.
- `tests/Feature/People/NotesAndDocumentsTest.php` (four tests) and `tests/Feature/People/GuardiansTest.php` (one
  test) checked what a teacher may do with a student's notes, documents and parents. They used a teacher with no
  class and a student in no class. They now use a teacher of the student's class (`teacherOf()` in
  `tests/Helpers/Portal.php`), and every assertion is kept. `NotesAndDocumentsTest` also checks that a teacher of no
  class gets 404.
- `tests/Feature/Access/MembershipTest.php`: a parent opening `/school` is now sent to `/portal` instead of seeing a
  403 page. The test adds a check that `/school/students` is still 403 for the parent.
- `tests/Feature/Subscriptions/SubscriptionSecurityTest.php`: this test pins every route whose address mentions
  payments. The six parent-portal routes were reviewed and added: start a checkout for one's own child, view it,
  return from the provider, ask the provider again, and download one's own receipt (parent and student). None of them
  can mark a payment as paid or touch a SaaS payment, billing action or subscription.
- `tests/Feature/Schema/MigrationsTest.php`: expects the six new tables and checks them in the rollback test. It also
  refuses competing table names (`message_templates`, `notification_templates`, `email_templates`, `email_logs`,
  `notification_logs`, `messages`, `sms_messages`, `sms_logs`).
- `tests/Pest.php` loads the new helpers and refreshes the database for the two new folders.

## Results

| Run | Tests | Result |
|---|---|---|
| `ParentPortalTest` | 7 | 7 passed on the first run. Rerun in full after the recipient lookups were batched (below): 7 passed, 134 assertions |
| `NotificationCentreTest` | 4 | 4 passed on the first run, 109 assertions |
| `TeacherAndStudentPortalTest` | 4 | First run: 2 passed, 2 errors, both mistakes in the test (the exam helper created a second Mathematics subject; a wrong class name). Second run: 3 passed, 1 error (the test changed the finance settings without the currency the form requires). Third run: 4 passed, 126 assertions |
| `PortalSecurityTest` | 6 | 5 passed, 1 error: the test entered marks for one of the two students in the class, so the paper could not be submitted. Test corrected; rerun 6 passed, 133 assertions |
| `AnnouncementsTest` | 4 | 3 passed, 1 failed: the announcements inbox returned 500 (fixed below). Rerun 4 passed, 112 assertions |
| `DeliveryAndPreferencesTest` | 7 | The preferences test failed: a switched-off channel was still used (fixed below). The template test expected the school's short name and did not order the audit rows (test corrected). Final rerun: 7 passed, 92 assertions |
| **Full suite, first run**, `php artisan test --parallel --processes=4` (6 h 37 min) | **747** | **741 passed, 5 failed, 1 error, 7,384 assertions.** 715 tests from Phase 11.1 plus the 32 new ones. All six were Phase 9 tests in `tests/Feature/People` (see below) |
| Rerun after the fixes: `GuardiansTest`, `ImportExportTest`, `StudentRecordsTest`, `TeacherAndStudentPortalTest`, `PortalSecurityTest` | 32 | 32 passed, 550 assertions |
| Rerun after the fixes: `NotesAndDocumentsTest` | 5 | 4 passed, 1 failed. The failure was caused by how the rerun was done (see the note below). The test then passed on its own (6 assertions), and a copy of the whole file run on its own passed |
| **Full suite, second run**, same command, after all the fixes (5 h 40 min) | **747** | **747 passed, 0 failed, 0 errors, 7,418 assertions.** Exit code 0 |

Four faults in the application were found and fixed:

- **Member preferences were ignored.** `NotificationPreferences::channelsFor` compared the stored channel (an enum)
  with a string, so a channel a member had switched off was still used. It now compares the enum values. Mandatory
  categories were never affected.
- **The announcements inbox returned 500** when it had announcements to show. `AnnouncementInbox::page` called an
  Eloquent-only method on a plain collection. Found by the in-process page check and by `AnnouncementsTest`.
- **An empty recipient list returned the wrong collection type.** `PortalRecipients::activeMembers([])` returned a
  plain collection, which the batched lookup could not use when no guardian had an account. It now always returns an
  Eloquent collection. Result and absence messages now look up the guardians and student accounts of all students in
  a fixed number of queries, instead of a few queries per student.
- **Office roles a school creates lost sight of every student** (found by the first full run, `ImportExportTest`).
  `StudentReach` treated everyone without `school.dashboard.view` or `academics.all_classes` as a teacher. A custom
  "Records Clerk" role with only `students.view` and `students.export` therefore exported no rows. The restriction
  now applies only to portal members (holders of `portal.access`, which includes the built-in teaching roles). Other
  holders of `students.view` see every student, as in Phase 9. A teaching account with no staff record still
  reaches no student.

The other five failures of the first full run came from Phase 9 tests that used a teacher with no class to look at a
student who is in no class. Under Phase 12 that teacher reaches no student, so the pages answered 404. The tests now
use a teacher of the student's class (the `teacherOf()` helper enrols the student and makes the teacher class or stream
teacher). Every assertion is kept, and one test adds that a teacher of no class gets 404. The files are
`NotesAndDocumentsTest` (four tests) and `GuardiansTest` (one test).

**A note on the hand-made parallel reruns.** To save time, the focused reruns ran four Pest processes at once, each
on its own test database. Without `php artisan test --parallel`, the processes share the fake storage folder
(`storage/framework/testing/disks/...`), and `Storage::fake()` empties it when a test starts. Laravel only separates
the folders when the parallel runner sets a token. `ImportExportTest`, running at the same time, emptied the folder
while the medical-document test was using it, so that test's download returned 404. The full suite uses
`--parallel` and is not affected.

### Query counts

Each page was requested twice inside one test, and the queries of the second request were counted: once with few
records and once with more. The temporary test that measured this was deleted afterwards.

| Page | Few records | More records |
|---|---|---|
| Parent portal home | 36 (one child) | 43 (two children) |
| Child page, fees tab | 31 | — |
| Notification centre | 15 (1 notice) | 15 (16 notices) |
| Announcement inbox | 15 (1 announcement) | 15 (7 announcements) |
| Announcements (administration) | 7 (1) | 7 (7) |
| Delivery log | 8 | 8 (six more announcements sent) |
| School dashboard | 31 | — |
| Finance dashboard | 32 | — |

The lists do not grow with the number of rows. The parent portal home grows by 7 queries per linked child. These are
the existing per-student summaries: current enrolment, attendance summary, fee account and coming examinations. The
number of children linked to one parent is small, so this was left as is. Before this measurement the home page took
11 queries per child. The active term was looked up again for each child, and each child's enrolment was loaded twice.
Both are now loaded once.

### Other checks

- **Code style and build.** `php -l` and Pint passed on all 91 new and changed PHP files. ESLint found no errors; the
  3 warnings are in files this phase did not change. Prettier was clean. Vitest passed 13 of 13, and `npm run build`
  succeeded.
- **Migration and rollback on `sms_saas_testing`.** Both migrations ran. `migrate:rollback --step=2` removed the six
  tables and the new columns, and migrating again restored them.
- **Development database.** See [database.md](database.md#integrity-checks-performed).

## Not verified

- **Browser.** No page was clicked through in a real browser. Layout on phones and the look of the PDFs were not
  checked by eye. The Inertia tests check the server side of each page (component and props), not its JavaScript.
  The communication, dashboard and template pages were requested in-process against the development database, with
  the developer account. This checks that each page renders on the server; it is not a browser test.
- **Real email delivery.** No message was sent through a real mail server. The `array` transport and the failing test
  transport show what the application records; they say nothing about a real server's delivery, spam filtering or
  bounces.
- **Queue worker.** No `queue:work` process was run against the `database` queue. The jobs were run directly in the
  test process (see above). The scheduler entry (`announcements:publish-due`, every minute) was tested by
  calling the command, not by running `schedule:work`.
- **Live payment providers.** Online payment from the parent portal was tested only with the provider faked.
- **SMS.** Only the integration point exists (counted as `sms_unavailable`); nothing is sent. SMS is Phase 13.
- **Load.** No load test was run. Query counts were measured on the main pages with one and with several records
  (see Results).
