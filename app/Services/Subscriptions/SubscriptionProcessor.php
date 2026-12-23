<?php

namespace App\Services\Subscriptions;

use App\Enums\Subscriptions\BillingActionStatus;
use App\Enums\Subscriptions\BillingActionType;
use App\Enums\Subscriptions\SubscriptionChangeStatus;
use App\Enums\Subscriptions\SubscriptionEventType;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\Subscriptions\SubscriptionChange;
use App\Services\Tenancy\SchoolContext;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Scheduled subscription processing. Each step selects candidates, then re-reads and locks every subscription in its own
 * transaction and re-checks the condition, so the job is idempotent, retry-safe and safe against a second run in
 * parallel (the command also holds an atomic lock). One failing school never stops the others.
 */
class SubscriptionProcessor
{
    public const TASKS = ['trials', 'trial-reminders', 'quotes', 'renewals', 'period-ends', 'grace-reminders', 'grace-expiry'];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly SubscriptionEngine $engine,
        private readonly SubscriptionHistory $history,
        private readonly SubscriptionNotifier $notifier,
    ) {}

    /**
     * @param  array<int, string>|null  $only
     * @return array<string, int>
     */
    public function run(?array $only = null): array
    {
        $results = [];

        foreach (self::TASKS as $task) {
            if ($only !== null && ! in_array($task, $only, true)) {
                continue;
            }

            $results[$task] = match ($task) {
                'trials' => $this->each($this->candidates(SubscriptionStatus::Trial)->where('trial_ends_at', '<=', now()), fn ($s) => $this->engine->expireTrial($s)),
                'trial-reminders' => $this->each($this->candidates(SubscriptionStatus::Trial)->where('trial_ends_at', '>', now())
                    ->where('trial_ends_at', '<=', now()->addDays((int) config('subscriptions.trial.reminder_days'))), fn ($s) => $this->trialReminder($s)),
                'quotes' => $this->expireQuotes(),
                'renewals' => $this->each($this->candidates(SubscriptionStatus::Active, SubscriptionStatus::PastDue)->where('cancel_at_period_end', false)
                    ->where('current_period_end', '<=', now()->addDays((int) config('subscriptions.billing.renewal_lead_days'))), fn ($s) => (bool) $this->engine->openRenewal($s)?->wasRecentlyCreated),
                'period-ends' => $this->each($this->candidates(SubscriptionStatus::Active, SubscriptionStatus::PastDue)->where('current_period_end', '<=', now()), fn ($s) => $this->engine->rollover($s) !== null),
                'grace-reminders' => $this->each($this->candidates(SubscriptionStatus::PastDue, SubscriptionStatus::GracePeriod)->where('grace_ends_at', '>', now())
                    ->where('grace_ends_at', '<=', now()->addDays((int) config('subscriptions.grace.reminder_days'))), fn ($s) => $this->graceReminder($s)),
                'grace-expiry' => $this->each($this->candidates(SubscriptionStatus::PastDue, SubscriptionStatus::GracePeriod)->where('grace_ends_at', '<=', now()), fn ($s) => $this->engine->expireGrace($s)),
            };
        }

        Log::info('subscriptions.processed', $results);

        return $results;
    }

    private function candidates(SubscriptionStatus ...$statuses): Builder
    {
        return SchoolSubscription::query()->withoutSchoolScope()->whereIn('status', array_map(fn ($s) => $s->value, $statuses));
    }

    /**
     * @param  Closure(SchoolSubscription): bool  $step
     */
    private function each(Builder $query, Closure $step): int
    {
        $changed = 0;

        $this->context->runAsPlatform(function () use ($query, $step, &$changed): void {
            foreach ($query->pluck('id') as $id) {
                try {
                    $done = DB::transaction(function () use ($id, $step): bool {
                        $subscription = SchoolSubscription::query()->withoutSchoolScope()->whereKey($id)->with('school')->lockForUpdate()->first();

                        return $subscription !== null && $this->context->runAs($subscription->school, fn () => (bool) $step($subscription));
                    }, 3);
                    $changed += $done ? 1 : 0;
                } catch (Throwable $e) {
                    Log::error('subscriptions.processing_failed', ['subscription_id' => $id, 'error' => $e->getMessage()]);
                    report($e);
                }
            }
        });

        return $changed;
    }

    private function trialReminder(SchoolSubscription $subscription): bool
    {
        if ($subscription->status !== SubscriptionStatus::Trial || $subscription->trial_ends_at === null || ! $subscription->trial_ends_at->isFuture()) {
            return false;
        }

        $recorded = $this->history->record($subscription, SubscriptionEventType::TrialEnding, ['trial_ends_at' => $subscription->trial_ends_at->toIso8601String()],
            idempotencyKey: "trial_ending:{$subscription->getKey()}:{$subscription->trial_ends_at->getTimestamp()}");

        if ($recorded) {
            $this->notifier->send($subscription, 'trial_ending', 'Trial nearing expiry', "The free trial ends on {$subscription->trial_ends_at->toFormattedDayDateString()}.");
        }

        return $recorded;
    }

    private function graceReminder(SchoolSubscription $subscription): bool
    {
        if (! in_array($subscription->status, [SubscriptionStatus::PastDue, SubscriptionStatus::GracePeriod], true) || $subscription->grace_ends_at === null || ! $subscription->grace_ends_at->isFuture()) {
            return false;
        }

        $recorded = $this->history->record($subscription, SubscriptionEventType::GraceEnding, ['grace_ends_at' => $subscription->grace_ends_at->toIso8601String()],
            idempotencyKey: "grace_ending:{$subscription->getKey()}:{$subscription->grace_ends_at->getTimestamp()}");

        if ($recorded) {
            $this->notifier->send($subscription, 'grace_ending', 'Grace period ending', "Access ends on {$subscription->grace_ends_at->toFormattedDayDateString()} unless the renewal is paid.", true);
        }

        return $recorded;
    }

    /** Upgrade quotes stop being payable when the period they were priced for ends. */
    private function expireQuotes(): int
    {
        $ids = SubscriptionBillingAction::query()->withoutSchoolScope()->where('status', BillingActionStatus::Pending->value)
            ->whereNotNull('expires_at')->where('expires_at', '<=', now())->pluck('school_subscription_id')->unique();

        return $this->each(SchoolSubscription::query()->withoutSchoolScope()->whereIn('id', $ids), function (SchoolSubscription $subscription): bool {
            $actions = SubscriptionBillingAction::query()->forSchool($subscription->school_id)->where('school_subscription_id', $subscription->getKey())
                ->where('status', BillingActionStatus::Pending->value)->whereNotNull('expires_at')->where('expires_at', '<=', now())->lockForUpdate()->get();

            foreach ($actions as $action) {
                $action->forceFill(['status' => BillingActionStatus::Cancelled, 'cancelled_at' => now(), 'cancellation_reason' => 'Quote expired'])->save();

                if ($action->type === BillingActionType::Upgrade) {
                    SubscriptionChange::query()->forSchool($subscription->school_id)->where('billing_action_id', $action->getKey())
                        ->where('status', SubscriptionChangeStatus::PendingPayment->value)
                        ->update(['status' => SubscriptionChangeStatus::Cancelled->value, 'cancelled_at' => now(), 'blocked_reason' => 'Quote expired']);
                    $this->history->record($subscription, SubscriptionEventType::ChangeCancelled, ['billing_action' => $action->reference, 'reason' => 'quote_expired']);
                }
            }

            return $actions->isNotEmpty();
        });
    }
}
