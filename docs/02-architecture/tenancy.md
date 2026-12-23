# Multi-tenancy architecture (Phase 3)

## 1. Architecture

One Laravel application, one MySQL database and one schema serve every school. A school is identified by the **host name** of each request. The
central platform has its own hosts. School-owned rows carry `school_id`, and the server (never the browser) decides which school a request belongs to.

```mermaid
flowchart LR
    A[Incoming request] --> B[Host header]
    B --> C[TenantResolver<br/>normalise and look up]
    C -->|platform host| D1[SchoolContext: platform]
    C -->|registered school domain| D2[SchoolContext: school]
    C -->|suspended / deactivated| E1[403 / 410 page]
    C -->|unknown| E2[404]
    D1 --> F[ResolveSchoolTenant middleware]
    D2 --> F
    F --> G{Route group}
    G -->|tenant.platform| H1[Platform route / controller]
    G -->|tenant.school| H2[School route / controller]
    H2 --> I[BelongsToSchool + SchoolScope]
    H1 --> I
    I --> J[(MySQL: WHERE school_id = current school)]
```

## 2. Shared database design

No per-school databases or applications. Ownership of every table is documented in `docs/03-database`. `schools` and `school_domains` are platform-owned
(the tenant registry); `school_profiles`, `school_settings`, `academic_years` and `academic_terms` are school-owned.

## 3. Domain and subdomain resolution

| Host | Result |
|---|---|
| `platform.test`, `admin.platform.test`, and anything in `CENTRAL_HOSTS` | Central platform |
| `brightfuture.platform.test` with an active, verified `school_domains` row | That school |
| `www.platform.test`, `status.platform.test` (reserved labels) | Unknown, even if a row exists |
| `sneaky.example.org` stored as a *subdomain* row | Unknown: subdomain rows must sit under `SCHOOL_DOMAIN_SUFFIX` |
| A custom domain that is not verified | Unknown |
| A domain with `is_active = false` | Unknown |
| `platform.test.evil.com`, `bad host`, empty host | Unknown |

No school host names are hard-coded. A school may have several domains; the one with `is_primary = 1` is its primary domain (at most one per school, enforced by the database).

## 4. TenantResolver (`app/Services/Tenancy/TenantResolver.php`)

Normalises the host (lower case, port and trailing dot removed, strict DNS-name validation), recognises central hosts, looks up `school_domains`, applies the
rules above and the lifecycle policy below, and returns an immutable `TenantResolution` (`platform`, `school`, `unavailable` or `unknown`). It is bound as a **scoped** service,
so its per-host cache lasts for one request or job.

## 5. SchoolContext (`app/Services/Tenancy/SchoolContext.php`)

Holds the current school or the platform marker. Registered as a **scoped** service: one instance per request or queued job, never a static property.
Each new instance starts by clearing Spatie's permission team, which is a singleton, so a request or job never inherits a team left behind by earlier work. How the team and the user's roles follow the context is described in [authentication and authorization §8](../07-development/authentication-and-authorization.md#8-team-context-management).
Methods: `school()`, `schoolOrFail()`, `id()`, `idOrFail()`, `hasSchool()`, `isPlatform()`, `isUnset()`, `set()`, `markPlatform()`, `clear()`,
`runAs($school, $callback)` and `runAsPlatform($callback)` (both restore the previous state in a `finally`). Three states:

| State | Meaning | School-owned reads | School-owned creates |
|---|---|---|---|
| School | Request or job for one school | limited to that school | `school_id` forced to that school |
| Platform | Explicit platform operation | all schools | `school_id` must be given explicitly |
| Unset | Nothing declared (console, tests, forgotten job) | **refused** (exception) | allowed only with an explicit `school_id` |

## 6. ResolveSchoolTenant middleware

Prepended to the `web` group in `bootstrap/app.php`, so it runs before sessions, authentication and route-model binding. It clears any previous context, resolves the host, then
sets the platform or school context, or throws (`404` unknown, `403` suspended, `410` deactivated). `terminate()` clears the context again. `/health` and Laravel's `/up` are exempt so
load balancers can probe by IP.

## 7. Platform and school route separation

| File | Middleware | Reachable on |
|---|---|---|
| `routes/web.php` | `web` | any valid host (welcome page, Fortify login/reset) |
| `routes/platform.php` | `web`, `tenant.platform`, `auth`, `account.active`, `platform.access` | central hosts only (a school host gets 404) |
| `routes/school.php`, `routes/portals.php` | `web`, `tenant.school`, `auth`, `account.active`, `school.member` | school hosts only (a central host gets 404) |

The tenant check runs before authentication, so a missing tenant never redirects to a login page. Since Phase 4 the groups also run `account.active`, then `school.member` (school and portal) or `platform.access` (platform) after `auth`.
After login, Fortify's response redirects to `/school` on a school host and `/platform` on a central host.

## 8–10. Tenant-aware models, school id assignment and query scoping

Every school-owned model uses `App\Models\Concerns\BelongsToSchool` and **omits `school_id` from `#[Fillable]`**.

- **Reads** are limited by `SchoolScope`: `WHERE <table>.school_id = <current school>`. This also covers `find`, route-model binding, relationships, and builder `update()` / `delete()`.
- **Creates** take `school_id` from the context. A different value throws `TenantViolationException` (403). With no context, a creation without an explicit `school_id` throws.
- **Updates** can never change `school_id` (an `updating` hook throws, even for the platform).
- **Deletes** go through the same scoped queries, so another school's row is simply not found.
- **Platform access** is explicit: `Model::forSchool($school)` (not allowed to name another school inside a school context) or `SchoolContext::runAsPlatform()`. Removing the restriction with `withoutSchoolScope()` is refused inside a school context.
- The database backs this up: composite foreign keys (for example `academic_terms (academic_year_id, school_id)`) stop a row pointing at another school's parent.

Rules for future developers:

1. Table has `school_id` → model uses `BelongsToSchool`, `school_id` not fillable.
2. Never read `school_id` from a request. Create records inside the request's context (or `runAs($school, ...)` in console code and seeders).
3. Use Eloquent, not `DB::table()`: raw queries bypass the scope. If raw SQL is unavoidable, add `where school_id = ?` from `SchoolContext::idOrFail()`.
4. Route parameters that identify school-owned records use route-model binding; the scope turns another school's id into a 404.
5. Console commands, seeders and tests must declare a context (`runAs` or `runAsPlatform`).

## 11. File storage convention

`App\Services\Tenancy\SchoolStorage` builds paths `schools/{school_id}/{category}/{file}` for the categories in `SchoolFileCategory`
(`logos`, `students`, `staff`, `report-cards`, `invoices`, `documents`, `exports`). Files use a **private** disk (`SCHOOL_STORAGE_DISK`, default `local`) and are never exposed by URL; future downloads go through a controller
that calls `assertOwned($path)` and, from Phase 4, checks the user's permission. Only a school's logo may use a public disk (`SCHOOL_LOGO_DISK`). File names containing separators, `..` or null bytes are refused.

## 12. Queue context convention

Request middleware does not run in workers. A tenant job:

1. uses `App\Jobs\Concerns\TenantAware` and calls `$this->captureSchoolContext()` in its constructor (dispatching without a school throws);
2. carries only the school id; the trait's `middleware()` adds `RestoreSchoolContext`;
3. on the worker, `RestoreSchoolContext` loads the school, runs `handle()` inside `runAs($school)` (so Spatie's team is that school's) and always restores a clean context, with no team;
4. skips (deletes) the job when the school is suspended or deactivated, and fails it when the school no longer exists;
5. platform jobs override `requiresSchool(): false` and run in the platform context.

Jobs that define their own `middleware()` must include `new RestoreSchoolContext`.

## 13. School lifecycle handling

| `schools.status` | Tenant access | Response |
|---|---|---|
| `onboarding` (pending setup) | Allowed, so setup can be completed | normal |
| `active` | Allowed | normal |
| `suspended` | Blocked | 403, `errors/school-unavailable` |
| `deactivated` | Blocked | 410, `errors/school-unavailable` |
| soft-deleted (archived) | Blocked, indistinguishable from unknown | 404 |
| no matching active domain | Blocked | 404 |

Subscription status is separate and not evaluated here (Phase 6). Nothing is physically deleted by tenant resolution; academic years and terms use `RESTRICT`, so permanently deleting a school that has academic history is refused by MySQL.

## 14. Security and isolation rules

- The tenant comes only from the validated `Host`. `X-Forwarded-Host` is not trusted (`trustProxies` is limited to `X-Forwarded-For/Port/Proto`).
- Outside local development and tests, Laravel's trusted-host check accepts only the central hosts and `<label>.SCHOOL_DOMAIN_SUFFIX`.
- `school_id` is never mass-assignable and never read from input.
- Reads fail closed when no context exists; ownership cannot change; relationships cannot reach another school.
- Cookies are host-only (`SESSION_DOMAIN` empty), so a session on one school's host is not sent to another school's host. Phase 4 decides whether a shared login is needed.
- Inertia shares only `publicId`, `name`, `slug`, `status` and `logoUrl` of the current school, no internal ids.

## 15. Local development

Add `.env` values (defaults shown in `.env.example`):

```
APP_URL=http://admin.platform.test:8000
PLATFORM_DOMAIN=platform.test
CENTRAL_HOSTS=localhost,127.0.0.1
```

Make the names resolve to your machine, using one of:

- **Hosts file** (simplest): add `127.0.0.1 platform.test admin.platform.test sample-school.platform.test` and one line per school you create.
- **Wildcard DNS**: `dnsmasq` with `address=/platform.test/127.0.0.1`, or Laravel Herd / Valet, which serve `*.test` automatically.
- **Local proxy**: any reverse proxy forwarding `*.platform.test` to `php artisan serve`.

Then run `php artisan serve` and open `http://admin.platform.test:8000/platform` for the platform and `http://sample-school.platform.test:8000/school` for the seeded school (`php artisan db:seed`).
`http://localhost:8000` still works as a central host.

## 16. Production requirements

- Wildcard DNS (`*.yourdomain`) pointing at the load balancer, plus the apex and `admin` records.
- A wildcard TLS certificate for `*.yourdomain`; HTTPS only (the app forces HTTPS in production).
- `APP_ENV=production`, `APP_DEBUG=false`, `PLATFORM_DOMAIN`, `SCHOOL_DOMAIN_SUFFIX` set; do not list `localhost` in `CENTRAL_HOSTS`.
- `TRUSTED_PROXIES` set to the load balancer addresses as a **real environment variable** (it is read before the config cache).
- The web server must pass the original `Host` header and reject unknown hosts where possible.
- Custom domains need extra work (certificate per domain, trusted-host extension); not in Phase 3. Changing a school's subdomain must be an authorised platform operation; DNS and domain provisioning are not automated.

## 17. Known limitations before Phase 4

- Phase 4 added membership and role checks on school, portal and platform routes (see [authentication-and-authorization](../07-development/authentication-and-authorization.md)). Isolation of school-owned data is still enforced by the tenant scope; authorisation is a separate layer on top.
- Sessions are per host; there is no cross-subdomain single sign-on.
- Only four school-owned models exist, so isolation is tested on those; future models must follow the rules above.
- The trusted-host patterns do not cover custom domains yet.
- The tenant checks have been written and tested with Pest but, in this repository's authoring environment, were **not executed** (no Composer or MySQL); run `php artisan test`.
