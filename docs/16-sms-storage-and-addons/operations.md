# Operations

## After deploying Phase 13

1. `php artisan migrate` (two additive migrations, see [database.md](database.md)).
2. `php artisan access:sync` (new permissions and role defaults).
3. `php artisan storage:scan` once, to record files stored before Phase 13 (safe to run again; it never moves files).
4. In Platform → SMS → Settings, review the policy (credits per segment, allowance expiry and trials, undelivered
   refunds, length and recipient limits, delivery-report window).
5. In Platform → Add-ons, create and price the SMS credit packs, storage, training and onboarding add-ons that are
   actually sold, and offer them on the right plans.
6. **Set the storage of every plan** in Platform → Plans and pricing (Phase 13.1): until a plan's storage is set,
   schools on it cannot upload any file (documents, photos, logos, attachments, imports); existing files stay
   available. Storage cannot be lowered or removed later while schools use the plan. No quantity is preset.
6. SMS stays unavailable until a real provider adapter exists and is configured (see [sms-providers.md](sms-providers.md)).

## Queue

SMS sending is queued work on the same worker as Phase 12 (database queue, default queue):

```
php artisan queue:work database --queue=default --tries=3 --backoff=60 --max-time=3600
```

`SendSmsMessage` declares `tries = 1` itself (it overrides `--tries`): further attempts are scheduled by `SmsSender`
with the provider's back-off, so a retried job never repeats a charge. `ProcessSmsBatch` may run up to three times;
its dedupe key means a rerun queues nobody twice. Jobs are dispatched after the database transaction commits.
Restart workers after deploying (`php artisan queue:restart`). With `QUEUE_CONNECTION=sync` (local development) texts
are handed to the provider during the web request.

## Scheduler

`php artisan schedule:run` every minute (cron), as for earlier phases. Phase 13 adds or relies on:

| Command | When | Does |
|---|---|---|
| `subscriptions:allocate-sms` | daily 01:30 | expires what is left of the allowance of every term that has ended (closed, replaced or past its end date) under `term_end`, the default, then allocates each active, not yet ended term's allowance once |
| `sms:process` | every 10 minutes | re-queues lost texts, fails interrupted sends with credits returned, checks or closes delivery reports |
| `storage:scan` | manual | records existing files once |

Both scheduled commands are idempotent, run on one server and do not overlap.

## Webhook endpoint

`POST https://<platform host>/webhooks/sms/<provider public id>` — shown on the provider's page. It needs no session or
CSRF token and is throttled (600 per minute per IP). Configure the same webhook secret at the provider and on the
provider record. Rejected requests appear under Platform → SMS → Reconciliation.

## Monitoring

- Platform → SMS: provider status, last 30 days of texts, wallets per school.
- Platform → SMS → Reconciliation: stuck texts, recent failures, texts awaiting reports, rejected and unmatched
  webhooks, wallets whose balance differs from their ledger.
- Logs: `sms.webhook_rejected`, `sms.provider_exception`, `sms.process_failed` (no texts, numbers or secrets).
