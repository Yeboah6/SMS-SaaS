# Mail and queue operations

Email from Phase 12 is **queued**: nothing is emailed in production unless a queue worker runs and a real mail
transport is configured. In-app notices and announcement inboxes do not depend on either.

## Configuration

| Setting | Development (`.env.example`) | Production |
|---|---|---|
| `QUEUE_CONNECTION` | `database` (the `jobs` table) | `database` or `redis`. Not `sync`: a slow or failing mail server would then slow down or break the request that sent the message. |
| `MAIL_MAILER` | `log` (messages are written to the log, **not delivered**) | `smtp`, `ses`, `postmark`, `mailgun`, … |
| `MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME` | placeholders | From the mail provider. Keep them in the server's environment or secret store, never in Git or in platform settings. |
| `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME` | `no-reply@example.test` | An address on a domain with SPF, DKIM and DMARC set up for the provider |

Tests use `MAIL_MAILER=array` and `QUEUE_CONNECTION=sync` (`phpunit.xml`).

## Processes to run in production

```bash
# Queue worker (keep it running with Supervisor, systemd or the host's process manager)
php artisan queue:work database --queue=default --tries=3 --backoff=60 --max-time=3600

# Scheduler (cron, every minute): publishes due announcements and runs the earlier phases' jobs
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

Restart workers after each deployment (`php artisan queue:restart`) so they load the new code. Keep the
`failed_jobs` table and check it (`php artisan queue:failed`); retry with `php artisan queue:retry`.

| Job | Queued by | Retries |
|---|---|---|
| `Illuminate\Notifications\SendQueuedNotifications` wrapping `SchoolEmail` | `SchoolNotifier` (each email) | 3 tries, backoff 60 s then 300 s |
| `App\Jobs\Communication\DeliverAnnouncement` | publishing an announcement | 3 tries, backoff 60 s then 300 s |
| `App\Jobs\Communication\NotifyResultsPublished` | publishing results | 3 tries |
| `SchoolInvitationNotification` (Phase 4, unchanged) | invitations | — |

## Tenant context on the worker

A queue worker has no school. Every Phase 12 job carries its school and restores it before doing anything:

- `DeliverAnnouncement` and `NotifyResultsPublished` use the existing `TenantAware` concern (`RestoreSchoolContext`).
- `SchoolEmail` carries `schoolId()`; its job middleware `RestoreNotificationSchoolContext` runs the send inside that
  school with `SchoolContext::runAs()` and always leaves the worker's context as it was. A notification without a
  school is refused (`MissingSchoolContextException`), never sent in the wrong school. If the school is no longer
  active, nothing is sent and the delivery is recorded as `skipped`.

## Failure handling

- The delivery row becomes `sent` only in `SchoolEmail::afterSending()`, which Laravel calls after the mail transport
  accepted the message.
- A failed attempt dispatches Laravel's `NotificationFailed`; `RecordEmailAttemptFailure` counts the attempt and keeps
  the error class and message (no body, no credentials). The row stays `queued` while the queue retries.
- When the retries run out, `SchoolEmail::failed()` marks the row `failed` with `failed_at`. A failed email is never
  recorded as sent.
- `sent` means the mail server accepted the message. Bounces and spam filtering after that are not tracked.
- Email bodies are not stored in `notification_deliveries` or the audit log.

## Checking a deployment

1. Set the mail variables and send yourself a portal invitation or a fee reminder from a test school.
2. Watch the delivery log (**Communication → Delivery log**): the row goes from `queued` to `sent` once the worker
   picks it up, or shows the error.
3. Confirm the message arrived and the link opens the school's own domain.

None of these steps were performed in Phase 12 (no mail server or worker was available); see
[testing.md](testing.md).
