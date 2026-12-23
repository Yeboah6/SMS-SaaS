# Platform users

A platform user is a global `User` with at least one platform role (team id `0`). There is no separate table.

- **List** shows only such accounts (search, role and status filters, 15 per page).
- **Add** (`platform.admins.manage`, i.e. Super Admin): creates the account with an unusable random password and sends the standard password-reset email so the person chooses their own; if the email already has an account only the role is added. The roles offered are those the administrator holds every permission of.
- **Roles**: assigned and removed through `PlatformRoleService`: no self-service, no granting a role with permissions the actor lacks, never the last Super Admin, and an administrator keeps at least one role (suspend the account instead).
- **Account status** (`platform.users.manage`): suspend or reactivate. `PlatformUserPolicy::manageAccount` blocks your own account and any account holding permissions you do not hold, so only a Super Admin can suspend a Super Admin. A suspended account is signed out on its next request and cannot sign in.
- **Details** show roles, status, last login, creation date and the audit entries about or by the person.
- **Roles and permissions page** is read-only. Role contents live in code (`PlatformRole`) and are changed by a release plus `access:sync`; editing them in the interface was deliberately not built.
- The CLI `platform:create-super-admin` remains the way to create the first Super Admin; there is no public route.
