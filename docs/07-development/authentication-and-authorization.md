# Authentication and authorization (Phase 4)

Four independent questions are answered separately for every request:

| Question | Answered by |
|---|---|
| Which school is this? | the host name (Phase 3: `TenantResolver`, `SchoolContext`) |
| May this person sign in at all? | the global account status (`users.status`) |
| Does this person belong to this school? | an **active** school membership |
| May they do this action? | a role's permissions, evaluated **in this school** (or on the platform) |

```mermaid
flowchart TD
    A[Request] --> B[ResolveSchoolTenant: host -> SchoolContext]
    B --> C{auth: signed in?}
    C -->|no| L[redirect to login]
    C -->|yes| D[account.active: account not suspended?]
    D --> E{route group}
    E -->|school / portal| F[school.member: active membership in THIS school?]
    E -->|platform| G[platform.access: any platform permission?]
    F -->|no| X[403]
    G -->|no| X
    F --> H[can: permission in this school's team]
    G --> I[can: platform permission in team 0]
    H --> J[Controller / service]
    I --> J
```

## 1. Global user identity

`users` is one table of people. Login (Laravel Fortify: sign in, sign out, password reset; registration is off) works on any host with one account.
Phase 4 added `status` (`active`, `suspended`), `suspended_at` and `last_login_at` through a corrective migration; the Phase 1 users migration is unchanged.
There is no `school_id` on `users`. A suspended account cannot sign in (the error is the same as for a wrong password), and an account suspended during a session is signed out on its next request.
Sign-in is rate limited (5 attempts per minute per email and IP).

## 2. School memberships

`school_memberships` connects one user to one school (`unique(school_id, user_id)`). A person can have many memberships, each independent.

| Status | Meaning | Grants access |
|---|---|---|
| `invited` | membership row exists, not yet accepted | no |
| `active` | normal member | **yes** |
| `suspended` | temporarily blocked, can be reinstated | no |
| `revoked` | ended; kept as history | no |

Transitions: `invited → active | revoked`, `active → suspended | revoked`, `suspended → active | revoked`, `revoked → invited` (a new invitation). Anything else throws.
Rows are never deleted. Revoking also removes the person's roles in that school. People cannot change their own membership, and cannot suspend, reinstate or revoke someone whose roles they could not have given out themselves (§6). Reinstating has had this check since Phase 10.1.
`SchoolMembershipService` is the only code that changes a status.

## 3. Platform-level roles

`Super Admin`, `SaaS Administrator`, `Billing Administrator`, `Support Administrator`, `Sales Administrator` (enum `PlatformRole`). They exist once for the whole platform, are evaluated only on central hosts, and need no school membership.
Only `Super Admin` holds `platform.admins.manage`, the permission needed to assign platform roles (`PlatformRoleService`). Nobody can change their own platform roles, give a role with more permissions than they hold, or remove the last Super Admin.

## 4. School-level roles

The 15 system roles in `SchoolRole` (Proprietor, Headteacher, School Administrator, Assistant Headteacher, Accountant, Bursar, Teacher, Class Teacher, Subject Teacher, Examination Officer, Admissions Officer, Inventory Officer, Non-teaching Staff, Parent, Student) are created **per school**, so each school has its own copies.
Schools can add custom roles. System roles cannot be renamed, edited or deleted (their names are reserved); to adjust access, create a custom role. A school role never appears in, or applies to, another school.

## 5. Permissions

The catalogue is the `Permission` enum (platform permissions added in Phase 5 are listed in [platform administration](../08-platform-administration/security.md)): 96 school permissions (`students.view`, `finance.manage`, `users.manage`, `roles.manage`, `marks.enter`, `portal.access`, …) and 22 `platform.*` permissions as of Phase 12. Phase 11 added 17 `finance.*` and 7 `inventory.*` permissions; see [finance and inventory permissions](../14-finance-and-inventory/security-and-permissions.md). Phase 12 added `announcements.manage`, `announcements.publish`, `communication.templates.manage` and `communication.deliveries.view`; see [portals and communication permissions](../15-portals-and-communication/security-and-permissions.md). A permission is added only when a module needs it. School roles can only contain school permissions.
`portal.access` is a *baseline* permission: it does not count when comparing how privileged two roles are.
`roles.assign_teaching` (Phase 10.1) lets its holder give out the system teaching roles without holding their academic permissions (§6).
The default role-to-permission mapping is in `SchoolRole::permissions()` and `PlatformRole::permissions()`; it is not "every role gets everything". Direct (per-user) permissions are not used and there is no code path to grant them.

## 6. Role assignment architecture

Assignments live in Spatie's `model_has_roles` with the team column `school_id`. `RoleManagementService` (school) and `PlatformRoleService` (platform) are the only places that assign roles. Invitation acceptance assigns the role the invitation was created for. Every method re-checks on the server that the actor:

- holds `roles.manage` (or `users.manage` for invitations) in this school;
- is not changing their own roles;
- may give out the role being granted, removed or invited to (`RoleAssignmentPolicy`, below);
- may manage the member whose roles change: they could have given out every role the member holds;
- targets an *active* member, and a role that belongs to *this* school.

Every assignment, removal, invitation and membership change is written to the school audit log with the actor.

### Role-assignment policy (Phase 10.1)

`App\Services\Authorization\RoleAssignmentPolicy` decides which school roles a member may give out and whose access
they may change. Invitations, role assignment and removal, suspension, reinstatement and revocation all ask it.

**The default rule (since Phase 4).** An actor may give out a role only when they hold every permission in it,
`portal.access` aside. Nobody can create a member more powerful than themselves.

**The one exception.** The default rule tied staff administration to academic work: to invite or manage a teacher,
an administrator had to hold the teacher's `marks.enter` and `report_cards.remark`. Holders of `roles.assign_teaching`
may give out a role without holding those two permissions, under three conditions:

- the role is one of this school's system teaching roles: Teacher, Class Teacher or Subject Teacher. Custom roles never
  qualify, and their names cannot copy a system role's;
- only `marks.enter` and `report_cards.remark` may be missing from the actor. Every other permission in the role must
  be held, so a teaching role that carried more (for example `results.publish`) could not be given out this way;
- the actor's permissions are read for the current school only. A permission held in another school never counts.

The actor never receives the delegated permissions. The person given the role works within the teacher's scope:
marks and remarks only for the classes, streams and subjects they are assigned to (`TeacherScope`).

**Managing a member.** Suspending, reinstating or revoking a member, or changing their roles, is allowed only when
the actor could have given out every role the member holds in this school. An administrator therefore manages teachers
but not a Proprietor, Headteacher, Assistant Headteacher, Examination Officer, Accountant or Bursar.

**What it does not allow.** It does not let anyone:

- assign roles to themselves;
- change system roles;
- put a permission they lack on a custom role (`roles.manage` still needs every permission it grants);
- give out a custom role carrying `marks.enter`;
- give out another school's role or a platform role, which are not found in the school and are refused by the
  services.

`School Administrator` holds `roles.assign_teaching`; Proprietor and Headteacher hold every school permission. The Access
page and the staff page offer only the roles the signed-in user may give out, and the services check again.

**Phase 11.** The Inventory Officer gained the `inventory.*` permissions, which the School Administrator does not hold.
Under the default rule the administrator can therefore no longer give out the Inventory Officer role, or manage members
who hold it; the Proprietor and Headteacher can. The Accountant and Bursar were already out of the administrator's reach
(`finance.manage`, `subscription.pay`) and gained more finance permissions. No exception was added, and the
administrator was not given inventory or finance permissions to keep the old behaviour (it holds `finance.view` only).

**Known limit.** Someone who may invite teachers can invite a second address they control and assign that account to
classes. That account still has only a teacher's scoped permissions, and the invitation, the role and the teaching
assignment are all audited with the actor. This was equally true before Phase 10.1 for every role an administrator
could invite.

## 7. Spatie configuration

`spatie/laravel-permission` with `teams => true` and `team_foreign_key => school_id` (`config/permission.php`, migration `2026_12_15_000002`). The package tables are used unchanged.
Spatie's pivot cannot hold a NULL team, so platform roles use the reserved team id `0` (`config('access.platform_team_id')`). A single guard (`web`) is used; separation comes from the team.

## 8. Team context management

Spatie's team id must always be the school being worked in, or the platform team, or none. Phase 9.2 corrected how
roles and permissions follow it.

- **Establishing the context.** `ResolveSchoolTenant` runs first in the `web` group. It resolves the host and calls
  `SchoolContext::set($school)` or `markPlatform()`. The team id is never read from a request. Every change of context
  calls the listener registered in `AppServiceProvider`, which sets Spatie's team id to one of three values:
  - the school id;
  - the platform team (`access.platform_team_id`, `0`);
  - none.

  `runAs()` and `runAsPlatform()` change the context for one callback and restore the previous context, and so the
  team, in a `finally`.
- **Who is granted what.** `User::hasPermissionTo()` (used by `can()`, the Gate and `can:` middleware) adds these rules
  on top of Spatie:
  - the account must be active;
  - in a school, the user needs an **active membership**, and `platform.*` permissions never count;
  - on the platform, school permissions never count;
  - with no context, nothing is granted.
- **No stale roles or permissions.** Spatie loads `roles` and `permissions` for the current team and keeps them on the
  `User` object.
  - `User::setRelation()` records the team each was read for.
  - `User::relationLoaded()` treats them as not loaded once the team has changed, so Spatie reads them again.
    `User::getRelationValue()` reloads them with an explicit `load()`, so strict mode does not report it as lazy
    loading.
  - This holds for every `User` object, signed in or not. Roles eager-loaded for the current team are used without
    another query.

  Before Phase 9.2, only the signed-in user's relations were dropped on a change of context. Any other `User` object
  reused across schools, or between a school and the platform, kept the previous team's roles. Examples are a
  membership's user, an invitee, or a notification recipient.
- **Cleanup.** `ResolveSchoolTenant::terminate()` clears the context when a request ends, which resets the team to
  none. Spatie's `PermissionRegistrar` is a singleton and outlives requests and jobs. Every new `SchoolContext` starts
  by clearing it, so a team left behind by earlier work is never inherited. A new context comes with each request, and
  with each job after the worker forgets scoped instances.
- **Queued jobs.** Tenant jobs use `TenantAware` and `RestoreSchoolContext` ([tenancy §12](../02-architecture/tenancy.md)):
  - `handle()` runs inside `runAs($school)`, with that school's team, and the worker returns to no team afterwards;
  - platform jobs run inside `runAsPlatform()`;
  - jobs serialize their models, so each job reads roles afresh.
- **Permissions missing from the database.** `PlatformAccess` (sign-in audit, the `platform.access` middleware, the
  access summary) uses Spatie's `checkPermissionTo()`. A platform permission that has not been synchronised yet
  counts as not granted, instead of throwing on every sign-in and platform page.
- **Regression tests.** These protect against cross-school role leakage:
  - `tests/Feature/Access/TenantRoleIsolationTest.php`: same user in two schools, switching back and forth, no
    membership, suspended membership, platform and school separation, cleanup after requests, sequential requests,
    queued jobs, a fresh context after the worker resets, and invitation acceptance;
  - `ContextIsolationTest`, `MembershipTest` and `SchoolRolesTest`;
  - `tests/Feature/Tenancy/StorageAndJobsTest.php`.

## 9. Membership validation

`EnsureSchoolMembership` runs after `auth` on school and portal routes. The school comes from the host (Phase 3); the middleware asks `SchoolMembershipService` for the user's membership in that school and returns 403 unless it is `active`. Then `can:<permission>` checks the action. Neither step trusts anything from the request.

## 10. Platform access

Platform routes use `tenant.platform` → `auth` → `account.active` → `platform.access` (needs at least one `platform.*` permission) → `can:platform.dashboard.view`. A school role never grants platform access; a platform user without a membership cannot enter a school.

**First Super Admin.** Only from the command line:

```bash
php artisan platform:create-super-admin owner@yourdomain.com --name="Owner"      # prompts for a password
php artisan platform:create-super-admin owner@yourdomain.com --generate-password  # prints a one-time password
```

The password must be 12+ characters with mixed case and a number. The command refuses to run again when a Super Admin exists (`--force` overrides). There is no web endpoint and no default password; the local seeder creates `developer@example.test` only in the `local` environment.

## 11. Invitation flow

1. A member with `users.manage` posts an email and a role to `/school/invitations`. The role must be one of this school's roles that the inviter may hand out.
2. A 64-character random token is generated; only its SHA-256 hash is stored (`school_invitations.token_hash`). The link `https://<school-host>/invitations/<token>` is emailed through the configured mailer. Default expiry: 7 days (`INVITATION_TTL_DAYS`). A new invitation to the same address revokes the earlier one.
3. The link opens on the school's own domain. A token from another school is invalid there.
4. Accepting needs either an existing account (sign in, same email) or a new account (name and password). In one locked transaction the service finds or creates the account, creates or revives the membership, assigns the role and marks the invitation accepted.
5. Rejected: unknown, expired, revoked or already-used tokens, a different email address, an already-active or suspended membership, and an invitation whose role no longer belongs to the school.

Local testing: with the default `MAIL_MAILER=log` the email, including the link, is written to `storage/logs/laravel.log`. For a mailbox UI run Mailpit and set `MAIL_MAILER=smtp`, `MAIL_HOST=127.0.0.1`, `MAIL_PORT=1025`.

## 12. Account and membership lifecycle

| Level | States | Effect |
|---|---|---|
| Global account | `active`, `suspended` | suspended: cannot sign in anywhere |
| School membership | `invited`, `active`, `suspended`, `revoked` | only `active` enters that school |
| Platform role | none or one of five | platform administration only |
| School role | per school | actions inside that school |

They are independent: an active account can be suspended in one school, revoked in another and have no platform role.

## 13. Inertia authorization properties

Shared on every page as `authorization`: `context`, `isPlatformUser`, `roles`, `permissions` (only the ones the user actually has, for the current school or the platform) and a membership summary (`publicId`, `status`, `joinedAt`). Helpers: `useAuthorization()` → `can()`, `hasRole()`, `isPlatformUser`, `currentMembership`, and the `<Can permission="…">` component. **These only control what is displayed.**

## 14. Backend authorization conventions

- Protect every route with the right middleware group and a `can:<permission>` middleware; check again in services for sensitive actions.
- Use permission names, not role names, in checks.
- Never read a school, role or membership id as an authority: resolve records through the scoped models (another school's record is a 404).
- Never call `assignRole`/`givePermissionTo` from controllers; use the services.
- Write an audit entry for every sensitive change.

## 15. Audit logging

`AuditLogger` writes `school_audit_logs` (inside a school) or `platform_audit_logs`: actor, action, target, school, metadata, IP, time. Recorded: membership invited, activated, suspended, reinstated, revoked; invitation created, accepted, revoked; role created, updated, deleted, assigned, removed; platform role assigned or removed; Super Admin provisioning. Keys containing `password`, `token`, `secret`, `hash` or `authorization` are dropped. The full audit module and viewer come later.

## 16. Protecting a new controller

```php
// routes/school.php (already inside tenant.school + auth + account.active + school.member)
Route::get('/students', [StudentController::class, 'index'])->middleware('can:students.view');
// platform
Route::get('/schools', ...)->middleware('can:platform.schools.view');
```

Add the permission to `Permission`, map it in `SchoolRole`/`PlatformRole`, and use a model with `BelongsToSchool`. Existing schools keep their current roles: new default permissions are not pushed into existing roles (see seeding below).

**Seeding.** `AccessControlSeeder` (also run by `DatabaseSeeder`) creates every permission, the platform roles and each school's system roles. It is idempotent and never modifies an existing role. New schools get their roles from `PermissionSynchroniser::schoolRoles($school)`.

## 17. Testing

```bash
php artisan test --filter=Access      # Phase 4 security tests
php artisan test tests/Feature/Access/TenantRoleIsolationTest.php   # Phase 9.2 cross-school role isolation
php artisan test                      # everything
```

The tests use real MySQL data for two schools and several users (platform admin, administrators, ordinary members, suspended and revoked members, invitations) and cover sign-in, membership gates, school and platform roles, escalation attempts, invitations, context isolation and audit logging.
