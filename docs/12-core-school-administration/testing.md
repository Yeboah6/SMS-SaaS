# Testing

## Running the tests

```bash
php artisan test tests/Feature/People                       # Phase 9 only
php artisan test tests/Feature/People/CapacityIntegrationTest.php
php artisan test --parallel --processes=4                   # whole suite
npm test                                                    # Vitest (navigation and authorization helpers)
npm run lint                                                # ESLint
```

The Pest suite runs against the MySQL database `sms_saas_testing` (`_test_1` to `_test_4` in parallel runs), set in
`phpunit.xml`. MySQL is used because the capacity lock, the virtual-column unique indexes and the composite tenant
foreign keys must be checked on the real engine. Every test starts with `RefreshDatabase`, so the first test in each
process runs all migrations.

Mail uses the `array` driver and notifications are faked, so no message leaves the test run. Files go to a fake
private disk.

## Test files

`tests/Feature/People` holds 47 tests in seven files. The helpers in `tests/Helpers/People.php` and the coverage of
each file are listed in [the project testing guide](../08-testing/testing.md#phase-9-core-school-administration-tests-pest-testsfeaturepeople).

The tests call the real services, controllers, middleware and database. Only mail, notifications and the storage
disk are replaced. Each area is checked for its permission and for cross-school access.

Earlier tests changed in Phase 9:
- `tests/Feature/Schema/MigrationsTest.php` expects the 18 new tables and checks that later-phase tables do not exist.
- `tests/js/layouts.test.jsx` checks the People and Academics navigation by permission.
- `tests/Feature/Subscriptions/CapacityAndAddonsTest.php` expected the active student count to be unknown, because
  no enrolment module existed before Phase 9. It now expects a real count of 0 for a school without students.
- `tests/Feature/Auth/AuthenticationTest.php` and `tests/Feature/Access/ProvisioningAndSeedingTest.php` expected
  `/register` to return 404. They predate the Phase 8 school registration at that address. They now check that
  Fortify's account registration stays off and that `/register` creates no account.

Phase 8 tests corrected in Phase 9. These had never run before the whole-suite run below:
- `OnboardingWizardTest` used a Teacher to reach the school dashboard. Teachers use the portal and never had
  `school.dashboard.view`, so it now uses an Accountant.
- `PlatformOnboardingTest`:
  - It looked for the step label "Administrator". The label is "School administrator".
  - It expected the wizard of a platform-created school to open at the administrator step. As
    [the onboarding lifecycle](../11-school-onboarding/lifecycle-and-states.md) describes, it opens at
    *School information*, because the platform form leaves those details optional.
- `SchoolConfigurationTest` reuses one application for several requests, so the tenant resolver still remembered the
  old subdomain. The test now drops it, as every real request starts with a new one.
- `PublicRegistrationTest`: two subdomain data sets that the endpoint now normalises were replaced by a test of the
  normalisation and of the refusal on submit.

## Results

Runs on 23 December 2026, on the development machine (Windows, XAMPP MySQL):

| Run | Result |
|---|---|
| `php artisan test tests/Feature/People --parallel` (45 tests at the time) | 41 passed, 3 failed, 1 error. The failures came from two mistakes in the test helpers and one application bug (an import with guardian columns but no `guardian_email` column failed on confirmation). All three are fixed |
| `php artisan test --parallel` (whole suite, after the fixes; 3 h 7 min) | 588 tests: 573 passed, 14 failed, 1 error. All 47 Phase 9 tests passed. Seven failures were out-of-date expectations in earlier tests, listed above, and are corrected. The other eight are older failures, listed below |
| The seven corrected tests, rerun against the already migrated test database | 7 passed (99 assertions) |
| `npm test` | 13 passed |
| `npm run lint`, `npm run build` | No errors (the build warns that the main chunk is larger than 500 kB) |
| `php artisan test --parallel --processes=4` (whole suite, after the Phase 9.2 corrections; 3 h 20 min) | 600 tests (the 588 above plus the 12 in `TenantRoleIsolationTest`): 600 passed, 0 failed, 0 errors, 4,038 assertions |

### Failures that predate Phase 9 (fixed in Phase 9.2)

These eight were already failing at Phase 6. Phase 9.2 found the cause of each and fixed it. None was fixed by
weakening a permission or an isolation check:
- **Sign-in in an empty test database.** Two tests (`Auth/AuthenticationTest`, `Access/AuthenticationTest`) sign in
  without seeding permissions. `RecordSuccessfulLogin` asked Spatie about a platform permission that did not exist,
  which threw, and sign-in failed with a server error. *Fixed in the application:* `PlatformAccess` uses
  `checkPermissionTo()`, so a permission missing from the database counts as not granted.
- **Roles after switching schools.** Three tests (`MembershipTest`, `ContextIsolationTest`, `SchoolRolesTest`) move
  the same `User` object between schools within one process. The roles loaded for the first school were reused for
  the second. *Fixed in the application:* `User` remembers which permission team its roles and permissions were read
  for, and reads them again for any other team. See
  [Team context management](../07-development/authentication-and-authorization.md).
- **Accepted invitation audit.** `AuditTest` did not find `invitation.accepted` in the school audit log. The test
  accepted the invitation while the inviting administrator was still signed in, so the application correctly refused
  it as an email mismatch. *Fixed in the test:* it signs out first and checks that the acceptance succeeds.
- **Seeder domain.** `DevelopmentSeederTest` expected `sample-school.sms.test`. The seeder uses the configured
  suffix, which is `platform.test` in the test environment. *Fixed in the test:* it reads the configured suffix.
- **Notification query.** `NotificationCentreTest` plucked `data.title` in SQL, which MySQL reads as a column of a
  table named `data`. *Fixed in the test:* it plucks from the loaded notifications.

### Checks against the development database

A script sent requests in-process through the real HTTP kernel to the development school
(`sample-school.platform.test`). The requests went through the real middleware, tenancy, validation, services and
MySQL. Everything ran in one transaction that was rolled back, files went to a scratch disk, and notifications were
faked. It covered:
- classes, streams and subjects;
- teachers and staff with identities;
- admission with class and stream;
- class capacity and subscription capacity (lowered to the current count, then a withdrawal freeing a place);
- guardians, with no account created;
- note visibility for an administrator, a teacher and an accountant;
- private documents;
- import and export;
- teaching assignments, identity regeneration and employment status;
- every list, detail and edit page.

64 of 65 checks passed. The remaining one was a mistake in the check, not in the application: a restricted note
without the permission is refused with 403, not with a validation error.

These checks found three bugs that the tests had not yet run into. All are fixed and covered by tests:
- Every teacher and staff record page returned an error, because the route's category reached the controller in
  the wrong argument position.
- An enrolling import into an academic year that had already ended passed the preview and then failed row by row on
  confirmation. It is now refused at upload.
- Excel leaves empty rows out of its files, which shifted the row numbers in import messages.

## What the tests do not cover

- **The pages in a real browser.** No browser was available in development. The pages pass ESLint, the production
  build succeeds, and the server-rendered page data for each page was checked with in-process requests. No page was
  clicked through, and no form was submitted from a browser.
- **Concurrent requests in production.** The capacity lock and the unique indexes are tested within one test process.
  In Phase 9.2, separate PHP processes enrolled students at the same time into a test school on the development MySQL
  server, with one place left. One process also held the school lock while the other two started. Exactly one was
  enrolled and the other was refused with the capacity message, and the count never exceeded the limit. This was not
  run against production, through the web server, or under real load.
- **Email delivery.** The invitation and identity-change messages are checked as notifications; none was sent through
  a real mail server.
- **Spreadsheets saved by other programs.** The import was tested with CSV files and with an `.xlsx` file built the way
  Excel saves one (text in shared strings, dates as numbers, empty rows left out). No file actually saved by Excel,
  LibreOffice or Google Sheets was uploaded.
