# Environments

| Variable | local | testing | staging | production |
| --- | --- | --- | --- | --- |
| `APP_ENV` | `local` | `testing` (set by `phpunit.xml`) | `staging` | `production` |
| `APP_DEBUG` | `true` | `true` | `false` | **`false` (enforced at boot)** |
| `APP_URL` | `http://localhost:8000` | – | staging URL | production URL |
| `DB_*` | local MySQL `sms_saas` | MySQL `sms_saas_testing` (set by `phpunit.xml`) | staging MySQL | production MySQL (dedicated user) |
| `SESSION_SECURE_COOKIE` | `false` | – | `true` | `true` |
| `SESSION_DOMAIN` | empty | – | parent domain (Phase 3) | parent domain (Phase 3) |
| `MAIL_MAILER` | `log` | `array` | real SMTP/provider | real SMTP/provider |
| `LOG_LEVEL` | `debug` | – | `info` | `warning` |

Never commit `.env`. Production also forces HTTPS, blocks destructive database commands (`migrate:fresh`, `db:wipe`) and applies the
stronger password rules.

## Tenancy variables

| Variable | Purpose |
|---|---|
| `PLATFORM_DOMAIN` | Apex domain of the platform (`platform.test` locally) |
| `PLATFORM_ADMIN_SUBDOMAIN` | Operator console label (default `admin`) |
| `SCHOOL_DOMAIN_SUFFIX` | Suffix for school subdomains; defaults to `PLATFORM_DOMAIN` |
| `CENTRAL_HOSTS` | Extra hosts treated as the platform, for example `localhost` (never in production) |
| `TRUSTED_PROXIES` | Proxies trusted for `X-Forwarded-For/Port/Proto` (not `X-Forwarded-Host`); set as a real environment variable |
| `SCHOOL_STORAGE_DISK` / `SCHOOL_LOGO_DISK` | Private disk for school files / disk for public logos |
| `INVITATION_TTL_DAYS` | Days a school invitation link stays valid (default 7) |
