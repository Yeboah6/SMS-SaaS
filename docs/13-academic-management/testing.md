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

`tests/Feature/Academics` holds 31 tests in five files, with helpers in `tests/Helpers/Academics.php`. The coverage
of each file is listed in [the project testing guide](../08-testing/testing.md#phase-10-academic-management-tests-pest-testsfeatureacademics).

The tests call the real services, controllers, middleware and database. Each area is checked for its permission, for
teacher scoping where it applies, and for cross-school access. `AcademicHttpTest` goes through the HTTP kernel:
every Phase 10 page is requested and its Inertia component and key props are asserted, the report card PDF is
downloaded and checked for a PDF header, and another school's records are requested by GET, PUT, POST and DELETE.

Earlier tests changed in Phase 10:

- `tests/Feature/Schema/MigrationsTest.php` expects the Phase 10 tables and columns.
- `tests/Pest.php` loads `tests/Helpers/Academics.php`.

No earlier test was changed to make it pass.

## Full regression run

The whole suite was run in parallel (`php artisan test --parallel --processes=4`, about 3 h 18 min).

| Run | Tests | Passed | Failed |
|---|---|---|---|
| Full suite | 630 | 610 | 20 (5 failures, 15 errors) |
| Affected files after the fix | 199 | 199 | 0 |

All 20 failures had one cause, in this phase's role defaults. Teacher roles gained `marks.enter` and
`report_cards.remark`, but the School Administrator did not. The Phase 4 escalation checks refuse to let anyone invite
to, or change the membership of, a role holding permissions they lack. So a School Administrator could no longer
invite a teacher, suspend or revoke one, or change a teacher's employment status. The failures were in
`InvitationTest`, `MembershipTest`, `AuditTest`, `TenantRoleIsolationTest` and `StaffAndIdentityTest`.

The fix gave the School Administrator both permissions (see
[security-and-permissions.md](security-and-permissions.md#default-roles)). The checks and the failing tests were left
unchanged. A new test in `AcademicHttpTest` checks that the administrator's defaults include every teaching role's
permissions and that an invitation to the Teacher role succeeds over HTTP.

The rerun covered every test file that uses the role defaults: `tests/Feature/Access`, `StaffAndIdentityTest`,
`SubscriptionSecurityTest`, `PlatformSecurityTest` and `tests/Feature/Academics`. The whole suite was not run again
after the fix.

The development database was checked before and after the full run: 88 tables and 604 rows each time, with no table
changed.

## Migrations

- Applied to the test database and the development database (`school_management_saas`). On the development
  database the 19 new tables were created and the row count of every existing table was unchanged.
- `php artisan access:sync` added the 15 new permissions to the development database and gave them to the default
  roles. `access:sync` only grants permissions it has just created. After the School Administrator fix, the two
  permissions were given to the development school's School Administrator role through the same synchroniser method
  (`PermissionSynchroniser::grantNewDefaults`). That added two rows to `role_has_permissions` and nothing else.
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
