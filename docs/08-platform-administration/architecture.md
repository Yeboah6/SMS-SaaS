# Architecture

## Layers

```
routes/platform.php         permission middleware per route (can:platform.*)
Http/Controllers/Platform   thin controllers: validate, call a service, return an Inertia page
Http/Requests/Platform      Form Requests (authorize + validate)
Policies                    SchoolPolicy, SupportTicketPolicy, PlatformUserPolicy (platform permissions only)
Services/Platform           business logic, transactions, audit and notifications
Services/Authorization      PlatformRoleService, PlatformAccess, PermissionSynchroniser (Phase 4, reused)
resources/js/pages/platform React pages
```

Rules followed throughout:

- Controllers never contain business rules; services re-check authorisation with policies (`Gate::forUser($actor)->authorize(...)`) so a service is safe even when called from elsewhere.
- Multi-step operations run in database transactions; lists use server-side pagination, filtering and sorting, and eager loading.
- Platform code reads school data through explicit, audited platform operations (`SchoolContext::runAsPlatform()`), never by removing tenant scopes inside a school request.

## Reused from earlier phases

Platform layout and shell (Phase 1/Scholaris), `SchoolContext`/tenant middleware (Phase 3), roles, permissions, `PlatformRoleService`, `AuditLogger`, `platform_audit_logs` (Phase 4), the `School`, `SchoolDomain`, `SchoolProfile`, `SchoolSetting` and academic models (Phase 2).

## Added in Phase 5

Migrations: `notifications`, `support_tickets`, `support_ticket_messages`, `system_settings`. Ten new platform permissions. Services `SchoolRegistrationService`, `SchoolStatusService`, `PlatformUserService`, `SupportTicketService`, `PlatformSettings`, `PlatformNotifier`, `PlatformDashboardService`, `PlatformActivityService`, `SchoolDirectory`. Command `access:sync`.

## Design reference

`scholaris-admin-style-guide.html` was not available in the project. The Scholaris console source (Lovable export) is the design reference: the stylesheet (`resources/css/app.css`) is the Scholaris stylesheet, the shell, panels, KPI cards, tables, tabs, pills and empty states follow it. Pages with no Scholaris design (platform users, roles, notifications, activity, support create/detail, settings detail) were built in the same format using the same classes.

## Sidebar

Sections and items are defined in `resources/js/constants/navigation.js` and filtered by the permissions the server shares with the page. Items for later phases were once shown disabled with a "Soon" label; since Phase 13 every item links to a working page (the disabled style is still supported but no item uses it). Hiding an item is presentation only; every route is protected on the server.
