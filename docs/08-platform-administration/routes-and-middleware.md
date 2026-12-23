# Routes and middleware

Platform routes are registered in `bootstrap/app.php` under the prefix `/platform` with the middleware stack

`web` → `tenant.platform` → `auth` → `account.active` → `platform.access`

so they exist only on central hosts, require a signed-in active account and at least one platform permission. School hosts get a 404 for every platform URL. Each route adds its own `can:` permission.

| Route | Method | Permission | Notes |
|---|---|---|---|
| `/platform` | GET | `platform.dashboard.view` | dashboard |
| `/platform/schools` | GET | `platform.schools.view` | list, search, filters, sorting, pagination |
| `/platform/schools/create`, `/platform/schools` | GET, POST | `platform.schools.manage` | create |
| `/platform/schools/{school}` | GET | `platform.schools.view` | private tabs also need `platform.schools.view_details` (audited) |
| `/platform/schools/{school}` | PATCH | `platform.schools.update` | contact details only |
| `/platform/schools/{school}/activate` | POST | `platform.schools.manage` |  |
| `/platform/schools/{school}/suspend` | POST | `platform.schools.suspend` | reason required |
| `/platform/schools/{school}/reactivate` | POST | `platform.schools.reactivate` |  |
| `/platform/users`, `/platform/users/{id}` | GET | `platform.users.view` | platform administrators only |
| `/platform/users/create`, `/platform/users`, `/platform/users/{id}/roles` | GET, POST, POST/DELETE | `platform.admins.manage` | create and role assignment |
| `/platform/users/{id}/status` | POST | `platform.users.manage` | policy: not yourself, not above your own permissions |
| `/platform/roles` | GET | `platform.roles.view` | read-only |
| `/platform/notifications`, `/…/read`, `/…/read-all` | GET, POST | `platform.notifications.view` | own notifications only |
| `/platform/activity` | GET | `platform.activity.view` |  |
| `/platform/support`, `/platform/support/{ticket}` | GET | `platform.support.view` |  |
| `/platform/support/create`, `…`, `/reply`, `/assign`, PATCH | GET, POST, PATCH | `platform.support.manage` |  |
| `/platform/settings`, logo | GET, PUT, POST, DELETE | `platform.settings.manage` |  |

Schools and tickets are addressed by public ULID; platform users by id, but only accounts that hold a platform role can be resolved (anything else is a 404), so school users cannot be probed.
