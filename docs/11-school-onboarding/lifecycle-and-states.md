# Lifecycle and states

The four state fields are independent. Each one is changed only by the service that owns it.

| Field | Values | Owner |
|---|---|---|
| `school_registrations.status` | `pending` → `completed`, `expired` or `cancelled` | `PublicRegistrationService` |
| `school_onboardings.status` | `not_started`, `in_progress`, `completed`, `abandoned` | `SchoolOnboardingService` |
| `schools.status` | `onboarding`, `active`, `suspended`, `deactivated` (from Phase 5) | `SchoolStatusService`, plus one onboarding transition (below) |
| `school_subscriptions.status` | Phase 6 states (`trial`, `pending_payment`, `active`, …) | `SubscriptionService` and the Phase 7 payment receiver |

## Onboarding status

```
platform-created ─► not_started ─┐
                                 ├─► in_progress ─► completed
self-registered  ─► in_progress ─┘        │
                                          ▼  (no activity for 30 days)
                                      abandoned ─► in_progress (on the next visit)
```

- **Start.** A school created by the platform starts at `not_started` and moves to `in_progress` when one of its administrators first opens the wizard. A self-registered school starts at `in_progress`, with the school, administrator and identity steps already done.
- **Abandonment.** `onboarding:process` (daily at 08:00) marks a set-up `abandoned` after `ONBOARDING_ABANDON_AFTER_DAYS` (default 30) without activity. Opening the wizard again resumes it and audits `onboarding.resumed`.
- **Reminders.** The same job emails a reminder after `ONBOARDING_REMINDER_AFTER_DAYS` (default 3) without activity. It sends one reminder per quiet period.
- **Completion.** Completing set-up re-checks every required step against the live data, not just the stored flags. It then sets `completed`, and moves a school in the `onboarding` operational state to `active`. A suspended or deactivated school is never changed. Subscription state and permissions are not touched.

## Steps

| # | Step | Required | Complete when |
|---|---|---|---|
| 1 | School information | yes | Type, at least one level, ownership, location and contacts are saved |
| 2 | Administrator | yes | The school has an active member |
| 3 | Plan | yes | The school has a subscription, or Enterprise was requested |
| 4 | School address | yes | An active primary domain exists |
| 5 | Profile and branding | no | Saved, or skipped |
| 6 | Academic year | yes | At least one academic year with a term exists |
| 7 | Grading | no | A grading system exists, or the step is skipped |
| 8 | Attendance | no | Settings saved, or skipped |
| 9 | Financial settings | no | Settings saved, or skipped |
| 10 | Notifications | no | Settings saved, or skipped |
| 11 | Review | — | "Complete set-up" |

Step progress is stored in `school_onboardings.steps` as `{step: {completed_at|skipped_at, by}}`. Every step can be
revisited, because going back simply loads the saved data. Skipped optional steps appear as reminders on the dashboard
after completion.
