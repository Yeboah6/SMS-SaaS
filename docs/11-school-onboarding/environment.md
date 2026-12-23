# Environment and scheduling

| Variable | Default | Meaning |
|---|---|---|
| `ONBOARDING_LINK_TTL_HOURS` | 48 | Lifetime of the registration confirmation link |
| `ONBOARDING_MAX_PENDING_PER_EMAIL` | 3 | Pending registrations kept for one email address |
| `ONBOARDING_REMINDER_AFTER_DAYS` | 3 | Days without activity before a set-up reminder |
| `ONBOARDING_ABANDON_AFTER_DAYS` | 30 | Days without activity before a set-up is marked abandoned |
| `SCHOOL_LOGO_DISK` | `public` | Disk for school logos (run `php artisan storage:link` for the public disk) |

Existing variables that matter here: `APP_URL`, `PLATFORM_DOMAIN`, `PLATFORM_ADMIN_SUBDOMAIN`,
`SCHOOL_DOMAIN_SUFFIX`, `CENTRAL_HOSTS`, `SESSION_DOMAIN` (keep it empty for per-host sessions), `MAIL_*` and the Phase 6
`SUBSCRIPTION_TRIAL_DAYS`.

## Scheduled job

`onboarding:process` runs daily at 08:00 (`routes/console.php`, `withoutOverlapping`, `onOneServer`). It does three
things:

1. Expires unconfirmed registrations and erases their password hashes.
2. Marks set-ups with no activity for 30 days as abandoned.
3. Emails one reminder per quiet period after 3 days.

It needs the Laravel scheduler (`php artisan schedule:run` every minute from cron, or `schedule:work`).
