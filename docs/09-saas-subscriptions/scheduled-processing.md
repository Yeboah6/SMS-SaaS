# Scheduled processing

## Commands

| Command | Schedule (`routes/console.php`) | Does |
|---|---|---|
| `subscriptions:process` | Hourly, `withoutOverlapping`, `onOneServer` | Tasks in order: `trials` (expire ended trials), `trial-reminders`, `quotes` (cancel expired upgrade/add-on quotes), `renewals` (raise renewal requests in the 7-day window, check scheduled downgrades), `period-ends` (renew paid / cancel at period end / start grace), `grace-reminders`, `grace-expiry` |
| `subscriptions:allocate-sms` | Daily 01:30, `withoutOverlapping`, `onOneServer` | Allocate the termly SMS allowance for schools whose current term has none yet |

`subscriptions:process --only=renewals --only=period-ends` runs selected tasks; unknown task names are rejected.

## Safety

- **Idempotent**: every state change is guarded by the current state and time; one-off effects (reminders, allocations, renewal requests, payment outcomes) use unique idempotency keys or unique constraints. Running twice changes nothing the second time (tested).
- **Transaction-safe**: each subscription is processed in its own transaction with the school and subscription rows locked (`SubscriptionLocks`), so a failure affects one school only and concurrent web requests wait.
- **Locked**: a cache lock (`subscriptions:process`, 30 minutes) prevents overlapping runs even outside the scheduler.
- **Logged**: per-task counts are printed; failures are logged (`subscriptions.process_failed` with the subscription and task) and the run continues with the next school.
- Notifications are sent only after the transaction commits and only for events that actually happened.

## Production cron

The Laravel scheduler must run every minute:

```
* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1
```

`onOneServer` needs a shared cache store (database or Redis) when more than one server runs the scheduler. Queue workers are needed for queued notifications if the mail channel is added later.
