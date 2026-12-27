# School Management System

A multi-school SaaS platform for private and public schools in Ghana, built and operated by **KEKStudios**.

> **Status: Phase 5 – SaaS administration portal.** Foundation, school schema, multi-tenancy, authentication and authorization
> (Phases 1–4) and the platform administration portal (dashboard, schools, platform users, notifications, activity logs, support,
> settings) exist. Subscriptions, billing, students and SMS are not built yet. No school management features have been built yet.

## Technology stack

| Area | Choice |
| --- | --- |
| Backend | Laravel 13 (PHP 8.3+) |
| Frontend | React 19 (JSX), rendered by Inertia.js 2 (modular monolith, no separate API) |
| Database | MySQL 8 |
| Styling | Tailwind CSS 4 with shadcn/ui-style components (Radix primitives) |
| Build | Vite 7 |
| Authentication | Laravel Fortify (login, logout, password reset) |
| Tests | Pest on PHPUnit (backend), Vitest + Testing Library (frontend) |

## Prerequisites

- PHP 8.3 or newer with the `pdo_mysql`, `mbstring`, `xml`, `ctype`, `tokenizer`, `fileinfo` and `openssl` extensions
- Composer 2
- Node.js 22 and npm 10
- MySQL 8 (or MariaDB 10.6+)

## Installation

```bash
composer install
cp .env.example .env
php artisan key:generate
```

### MySQL setup

```sql
CREATE DATABASE sms_saas CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Create a second database for tests:

```sql
CREATE DATABASE sms_saas_testing CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
```

Then set `DB_USERNAME` and `DB_PASSWORD` in `.env` (the application database is `sms_saas`, the tests use `sms_saas_testing`).
Use a dedicated MySQL user instead of `root` outside throwaway local setups.

```bash
php artisan migrate
php artisan db:seed      # roles and permissions everywhere; locally also developer@example.test / password (Super Admin + sample school admin)
npm install
```

## Running the application

```bash
php artisan serve        # http://localhost:8000
npm run dev              # Vite dev server with hot reload (second terminal)
```

`composer dev` starts the web server, queue listener and Vite together.

Sign in at `/login` with the seeded local user, `developer@example.test` / `password`.

### After upgrading

```bash
php artisan migrate
php artisan access:sync     # adds new permissions and gives the system roles their defaults
```

### First Super Admin (staging and production)

```bash
php artisan platform:create-super-admin you@yourdomain.com --name="Your Name"
```

### Local domains (multi-tenancy)

The platform lives on `admin.platform.test`, each school on its own subdomain. Point the names at your machine (hosts file, dnsmasq or Herd/Valet), for example:

```
127.0.0.1 platform.test admin.platform.test sample-school.platform.test
```

Platform: `http://admin.platform.test:8000/platform` · seeded school: `http://sample-school.platform.test:8000/school`.
`http://localhost:8000` also works as a platform host. Details: [docs/02-architecture/tenancy.md](docs/02-architecture/tenancy.md).

## Building assets

```bash
npm run build            # builds to public/build
npm run lint             # ESLint (replaces the former type-check as the static safety net)
npm run format           # Prettier
```

## Tests and checks

```bash
php artisan test         # backend (Pest; uses the sms_saas_testing MySQL database, never sms_saas)
npm test                 # frontend (Vitest)
php artisan route:list
php artisan migrate:status
php artisan about
```

## Environment configuration

All environment-specific values live in `.env`; `.env.example` documents every variable. See
[docs/07-development/environments.md](docs/07-development/environments.md) for local, testing, staging and production guidance.

## Documentation

- [Platform administration](docs/08-platform-administration/README.md)
- [Architecture](docs/02-architecture/foundation.md), [multi-tenancy](docs/02-architecture/tenancy.md) and [authentication and authorization](docs/07-development/authentication-and-authorization.md)
- [Database](docs/03-database/01-database-architecture.md): architecture, naming, inventory, ERD, data dictionary, migration register, decisions
- [Design system](docs/06-design/design-system.md)
- [Environments](docs/07-development/environments.md)
- [Testing](docs/08-testing/testing.md)
- [Reports, analytics and audit (Phase 14)](docs/17-reports-analytics-audit/README.md): school reporting workspace, platform analytics and MRR/ARR rules, activity logs, exports
