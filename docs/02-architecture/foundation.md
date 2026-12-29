# Phase 1 architecture

## Shape

A **modular monolith**: Laravel renders React pages through Inertia.js. There is no standalone SPA or JSON API.

## Backend decisions

- **Framework**: Laravel 13. Models use the native PHP attribute conventions of the installed skeleton.
- **Authentication**: Laravel Fortify (headless) with Inertia views, as in Laravel's own React starter kit. Only login, logout and
  password reset are enabled. **Public registration is disabled**: schools and users will be onboarded or invited in later phases.
- **Provider safeguards** (`AppServiceProvider`): strict Eloquent mode outside production, destructive database commands blocked in
  production, HTTPS forced in production, stronger password rules in production, immutable dates, and a startup failure if production
  runs with `APP_DEBUG=true` or without an `APP_KEY`.
- **Timezone** defaults to `Africa/Accra` (`APP_TIMEZONE`); locale is `en`.
- **Health**: `/up` (framework) and `/health` (JSON, includes a database connectivity check; returns 503 when MySQL is unreachable).
- **Errors**: 403 and 404 responses render the Inertia pages `errors/access-denied` and `errors/not-found` for browser requests.
  JSON requests keep Laravel's default JSON errors.

## Routing

`routes/web.php` holds public routes. `bootstrap/app.php` loads three further files, each with its own prefix, name prefix, tenant middleware (`tenant.platform` or `tenant.school`) and `auth`:

| File | URL prefix | Route name prefix | Phase 1 routes |
| --- | --- | --- | --- |
| `routes/platform.php` | `/platform` | `platform.` | `platform.dashboard` |
| `routes/school.php` | `/school` | `school.` | `school.dashboard` |
| `routes/portals.php` | `/portal` | `portal.` | `portal.home` |

Authentication routes come from Fortify, so there is no `routes/auth.php`.

Because every area is its own group, tenant middleware, school-subdomain constraints and platform authorization can be added to a
single group later without touching the others. The `/school` path prefix is a stand-in for per-school subdomains (Phase 3).

**Phase 1 limitation:** any authenticated user can open all three areas. Roles, permissions and school membership are deliberately
left to the authentication/authorization phase.

## Frontend structure

```
resources/js/
├── app.jsx                   Inertia entry point; assigns a persistent layout by page folder
├── components/
│   ├── ui/                   shadcn-style primitives (button, input, card, dialog, table, ...)
│   ├── shared/               app logo, page header + breadcrumbs, placeholder panel, error page, input error
│   └── navigation/           app shell, sidebar nav, notification menu, user menu
├── layouts/                  platform/, school/, portal/ (+ auth-layout.jsx)
├── pages/                    platform/, school/, portal/, auth/, errors/, welcome.jsx
├── hooks/                    use-appearance, use-flash-toasts
├── constants/                routes, navigation
├── components/charts/        Recharts wrappers in the Scholaris chart style (area, bar, donut, sparkline)
└── utils/                    cn()
```

All three workspace layouts compose one `AppShell` and only supply their own brand and navigation, so they can diverge without
duplicating the sidebar, top bar, notification area or profile menu.

Loading pages early (added 2026-12-28, see [performance.md](../18-testing-and-security/performance.md)):

- Pages are loaded through `utils/pages.js`, one file per page. Every menu item in `constants/navigation.js` names its
  `page`. The sidebar preloads the files of the member's menu pages while the browser is idle, and a page's file when
  its link is pointed at, focused or pressed.
- Menu links prefetch the page's data when pressed (`prefetch: 'hover'` on a few main items). The rules are in
  `utils/prefetch-guards.js`, installed in `app.jsx`.
- A GET route that records or changes something when opened must carry the `no.prefetch` middleware.
- Heavy pages may send slow data as Inertia deferred props (`Inertia::defer`), shown with `<Deferred>` and the
  placeholders in `components/shared/loading-skeleton.jsx`.

Validation messages (added 2026-12-29):

- Laravel's built-in messages name the field in words. `lang/en/validation.php` (`attributes`) holds the names for
  keys that do not read well (`q` is "search", `school_class_id` is "class"); every other field gets a name made from
  its key by `App\Support\FieldNames` (registered in `AppServiceProvider`): no `_id`, no raw `terms.0.name`.
- A list the person fills in row by row (terms, grades, components, invoice lines, purchase or sale rows, payment
  invoices, announcement classes, promotion rows) is named with `:position` so the message gives the row number:
  "The term 2 name field is required." Lists keyed by a student or staff member are not numbered; their rows are
  labelled by name on the page. A new list editor needs its entries in the language file.
- A message written for a field (`ValidationException::withMessages`, a rule's own message) is shown as written, so it
  should make sense on its own: say which record or row it is about when it is shown away from the field.
- Every error looks the same (2026-12-29): the field gets a red outline and a warning sign inside it, and the message
  sits under it. Server errors use `InputError` (class `input-error`); a field is marked by `aria-invalid` or by an
  `input-error` message right after it (or after the wrapper that holds it). Styles: "A field with an error" in
  `resources/css/app.css`.
- The browser's own checks (`required`, `type="email"`, `min`, `max`, `step`, `pattern`, `minlength`) never show the
  browser's pop-up bubble. `utils/form-validity.js`, installed in `app.jsx`, shows their message under the field in
  the server's wording ("The first name field is required."), named from the field's label (a radio or tick-box group
  from its legend), focuses the first field with a problem, and removes a message when its field is edited. The
  browser still blocks the form until the fields pass, and the server still validates everything.

Folders from the original structural guide that have no Phase 1 purpose were not created: `forms/`, `tables/`, `dialogs/`,
`charts/`, `contexts/`, `services/` and `ssr.jsx`. Server-side rendering is not enabled.

## Authentication and authorization

Implemented in Phase 4: global accounts, per-school memberships, Spatie teams for school and platform roles, invitations and audit logging. See [authentication-and-authorization](../07-development/authentication-and-authorization.md). The Phase 1 note that any signed-in user can open every area no longer applies.

## Multi-tenancy

Implemented in Phase 3: see [tenancy.md](tenancy.md). Routing changed from path-only separation to host-based tenant resolution: platform routes exist only on central hosts, school and portal routes only on registered school domains.

## Multi-tenancy preparation (Phase 1 note)

Nothing tenant-specific is implemented. The layouts show placeholder school identity, route groups are separate, no school is
hardcoded, and no code assumes a user belongs to exactly one school.
