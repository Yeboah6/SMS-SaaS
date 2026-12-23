# Database conventions (Phase 1)

- **Engine**: MySQL 8, `utf8mb4` / `utf8mb4_unicode_ci`. Default connection `mysql`; database `school_management`.
- **Schema**: only Laravel's default tables exist (`users`, `password_reset_tokens`, `sessions`, `cache`, `jobs` and related).
  No school or SaaS business tables are created in this phase.
- **Sessions, cache and queue** use the database driver by default.
- **Tests** run against in-memory SQLite (see `phpunit.xml`) so they need no MySQL server. Run migrations against MySQL
  locally to verify MySQL-specific behaviour.
- **Seeding**: `DatabaseSeeder` only creates a local developer account and does nothing outside the `local` environment.
- Models, factories and seeders follow Laravel defaults (`database/factories`, `database/seeders`).
