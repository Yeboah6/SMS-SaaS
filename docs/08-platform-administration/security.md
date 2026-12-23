# Permissions and security

**New platform permissions** (added to the Phase 4 catalogue): `platform.schools.view_details`, `.update`, `.suspend`, `.reactivate`; `platform.users.view`, `.manage`; `platform.roles.view`; `platform.activity.view`; `platform.notifications.view`; `platform.support.view`. Default mapping is in `PlatformRole::permissions()`:

| Role | Gets |
|---|---|
| Super Admin | everything |
| SaaS Administrator | dashboard, school view/details/manage/update/suspend/reactivate, subscriptions view, settings, users view/manage, roles view, activity, notifications |
| Billing Administrator | dashboard, school view, subscriptions view, billing, notifications |
| Support Administrator | dashboard, school view/details, support view/manage, notifications |
| Sales Administrator | dashboard, school view, subscriptions view, notifications |

**Upgrading an existing database:** run `php artisan access:sync`. It creates missing permissions and gives each new permission to the system roles whose defaults include it. Permissions that already existed are never re-added, so customisations survive.

**Controls**

- Every route has a `can:` permission; services re-authorise through policies. School permissions are never consulted, and `User::hasPermissionTo()` ignores `platform.*` permissions inside a school and school permissions on the platform.
- Browser input is never trusted for ownership: schools and tickets are resolved from route public ids, role names are checked against enums, the actor's permissions are compared before any role is granted.
- Reading private school information needs its own permission and is audited. No raw database access is exposed.
- Administrative actions are written to `platform_audit_logs`; secrets are stripped.
- Platform pages return 404 on school hosts and 403 for school users; suspended accounts are signed out.
- Frontend `can()` checks only hide controls.
