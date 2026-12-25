# Testing

## Running the tests

```bash
php artisan test tests/Feature/Academics                    # Phase 10 only
php artisan test --parallel --processes=4                   # whole suite
npm test                                                    # Vitest
npm run lint                                                # ESLint
```

The Pest suite runs against the MySQL database `sms_saas_testing` (`_test_1` to `_test_4` in parallel runs). MySQL
is needed because the virtual-column unique keys, the CHECK constraints and the composite tenant foreign keys of this
phase must be checked on the real engine.

## Test files

`tests/Feature/Academics` holds 33 tests in five files, with helpers in `tests/Helpers/Academics.php`. The coverage
of each file is listed in [the project testing guide](../08-testing/testing.md#phase-10-academic-management-tests-pest-testsfeatureacademics).

The tests call the real services, controllers, middleware and database. Each area is checked for its permission, for
teacher scoping where it applies, and for cross-school access. `AcademicHttpTest` goes through the HTTP kernel:
every Phase 10 page is requested and its Inertia component and key props are asserted, the report card PDF is
downloaded and checked for a PDF header, and another school's records are requested by GET, PUT, POST and DELETE.

Earlier tests changed in Phase 10:

- `tests/Feature/Schema/MigrationsTest.php` expects the Phase 10 tables and columns.
- `tests/Pest.php` loads `tests/Helpers/Academics.php`.

No earlier test was changed to make it pass.

Phase 10.1 added `tests/Feature/Access/RoleAssignmentPolicyTest.php` (11 tests) and three tests in
`AcademicHttpTest`:

- an administrator invites a teacher who then enters marks only for their own subject;
- examinations, marks, draft report cards, remarks and publication are closed to a School Administrator;
- a stream teacher reaches only their own stream's report cards, registers and dashboard figures.

It removed the Phase 10 test that required the administrator to hold every teaching permission, because the design
it checked was withdrawn.

A report card the user may not see is answered with 404, like another class's card, so its existence is not
confirmed. The stream test therefore expects 404 for stream B's card page, PDF and remarks, both as a draft and once
published, and checks that stream B's card was not changed. A user without `report_cards.remark` is stopped earlier by
the route (403).

## Full regression runs

All runs are in parallel (`php artisan test --parallel --processes=4`) against `sms_saas_testing_test_1` to `_4`.

| Run | Tests | Passed | Failed |
|---|---|---|---|
| Phase 10, full suite (3 h 18 min) | 630 | 610 | 20 (5 failures, 15 errors) |
| Phase 10, affected files after the temporary fix | 199 | 199 | 0 |
| Phase 10.1, focused: `tests/Feature/Access`, `tests/Feature/Academics`, `StaffAndIdentityTest`, `PlatformSecurityTest`, `SubscriptionSecurityTest` | 212 | 210, then 212 | 2, then 0 |
| Phase 10.1, full suite (4 processes, 5,156 assertions) | 644 | 644 | 0 (no failures, no errors) |
| Phase 11, full suite (4 processes, 6,255 assertions, 5 h 44 min; see [Phase 11 testing](../14-finance-and-inventory/testing.md#results)) | 697 | 697 | 0 (no failures, no errors) |
| Phase 11.1, full suite (4 processes, 6,679 assertions, 6 h 20 min; see [Phase 11.1 testing](../14-finance-and-inventory/testing.md#phase-111-independent-approval-and-provider-refunds)) | 715 | 715 | 0 (no failures, no errors) |

**The Phase 10 failures.** All 20 had one cause. Teacher roles gained `marks.enter` and `report_cards.remark`, but the
School Administrator did not. The Phase 4 checks refuse to let anyone invite to, or change the membership of, a role
holding permissions they lack. So a School Administrator could no longer invite a teacher, suspend or revoke one, or
change a teacher's employment status. The failures were in `InvitationTest`, `MembershipTest`, `AuditTest`,
`TenantRoleIsolationTest` and `StaffAndIdentityTest`.

**The temporary fix** gave the School Administrator both permissions. It was not approved, because it let
administrators enter marks and write remarks.

**Phase 10.1** removed both permissions and added `roles.assign_teaching` and `RoleAssignmentPolicy` instead (see
[security-and-permissions.md](security-and-permissions.md#staff-administration-and-academic-work-phase-101)).

**The focused run** first had two failures, both in the new tests: they expected 403 where the report card
controller answers 404 by design. The expectations were corrected, and both tests pass.

**The Phase 10.1 full suite** ran with four parallel processes against `sms_saas_testing_test_1` to `_test_4`.
It took 9 h 7 min of wall time, but the PC slept for about 4 h 28 min of that, so it ran for about 4 h 40 min.

**Development database.** Row counts were taken before and after the full suite. All 88 tables are still there.
Rows went from 945 to 947: one `platform.login` audit entry and one session. Both came from the developer
signing in at 08:51, not from the tests. No fixture schools or users appeared. In schools 1 and 3, all 15
system roles still match their default permissions.

## Migrations

- Applied to the test database and the development database (`school_management_saas`). On the development
  database the 19 new tables were created and the row count of every existing table was unchanged.
- `php artisan access:sync` added the 15 new permissions to the development database and gave them to the default
  roles. `access:sync` only grants permissions it has just created.
- The temporary Phase 10 fix was applied to the development database's School Administrator role (two rows). School 3
  ("perfectschool"), created through the platform screens while that fix was in place, got the same two permissions
  at creation.
- Phase 10.1, development database:
  - `php artisan access:sync` created `roles.assign_teaching` and gave it to the School Administrator, Proprietor and
    Headteacher roles of both schools;
  - a one-off script removed `marks.enter` and `report_cards.remark` from both schools' School Administrator roles;
  - net change: one `permissions` row and two `role_has_permissions` rows;
  - every system role of both schools was then compared with `SchoolRole::permissions()`, and all 15 match in each
    school.
- Phase 10.1 adds no migration.
- Rollback of the four migrations (`migrate:rollback --step=4`) and re-migration were run on the test database
  (MariaDB 10.4). The first attempt failed in `000001` because `DROP CHECK` is MySQL syntax. `down()` was corrected
  to drop the checks first with `DROP CONSTRAINT`. The second rollback removed every Phase 10 table, column, check and
  index and restored the Phase 9 unique key, and re-migration recreated all 19 tables.
- Rollback was not run on the development database.

## Not verified

- **No browser was used.** The pages were not clicked through, and their layout on phones, printing and the PDF's
  appearance were not checked by eye. The Inertia tests check the server side of each page, not its JavaScript.
- The development database has no classes, students or examinations, so pages there were checked only in their empty
  state (an in-process request for each page as the developer account, rolled back afterwards).
- Load and concurrency were not measured. Locks and unique keys are in place for concurrent saves, and the tests
  check the unique keys, but no two saves were run at the same moment.
