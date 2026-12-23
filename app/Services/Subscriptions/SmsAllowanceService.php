<?php

namespace App\Services\Subscriptions;

use App\Enums\AcademicStatus;
use App\Enums\Subscriptions\SmsTransactionType;
use App\Enums\Subscriptions\SubscriptionEventType;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Models\Academic\AcademicTerm;
use App\Models\Platform\School;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SmsWalletTransaction;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * The included SMS allowance is allocated once per school and ACADEMIC TERM, never per billing period: a monthly renewal
 * does not touch it. The database refuses a second allowance row for the same school and term.
 */
class SmsAllowanceService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly EntitlementService $entitlements,
        private readonly SmsWalletService $wallet,
        private readonly SubscriptionHistory $history,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return string allocated | already_allocated | not_entitled | not_configured | trial_excluded
     */
    public function allocate(School $school, AcademicTerm $term, ?User $actor = null): string
    {
        if ($term->school_id !== $school->getKey()) {
            return 'not_entitled';
        }

        $subscription = SchoolSubscription::query()->forSchool($school)->with('plan')->first();

        if ($subscription === null || ! $this->entitlements->grantsAccess($subscription)) {
            return 'not_entitled';
        }

        if ($subscription->status === SubscriptionStatus::Trial && ! config('subscriptions.sms.allowance_during_trial')) {
            return 'trial_excluded';
        }

        $credits = $subscription->sms_allowance_override ?? $subscription->plan->sms_allowance_per_term;

        if ($credits === null || $credits <= 0) {
            return 'not_configured';
        }

        if ($this->allocated($school, $term)) {
            return 'already_allocated';
        }

        try {
            $this->wallet->credit($school, SmsTransactionType::Allowance, $credits, [
                'academic_term_id' => $term->getKey(),
                'school_subscription_id' => $subscription->getKey(),
                'description' => "Included allowance for {$term->name}",
            ], $actor);
        } catch (UniqueConstraintViolationException) {
            return 'already_allocated';
        }

        $this->context->runAs($school, fn () => $this->history->record($subscription, SubscriptionEventType::SmsAllowanceAllocated, [
            'credits' => $credits, 'academic_term_id' => $term->getKey(), 'term' => $term->name, 'plan' => $subscription->plan->code,
        ], $actor, idempotencyKey: "sms_allowance:{$school->getKey()}:{$term->getKey()}"));

        $this->context->runAsPlatform(fn () => $this->audit->record('platform.subscription.sms_allowance_allocated', $subscription, [
            'credits' => $credits, 'academic_term_id' => $term->getKey(),
        ], $school, $actor));

        Log::info('subscriptions.sms_allowance_allocated', ['school_id' => $school->getKey(), 'term_id' => $term->getKey(), 'credits' => $credits]);

        return 'allocated';
    }

    public function allocated(School $school, AcademicTerm $term): bool
    {
        return SmsWalletTransaction::query()->forSchool($school)
            ->where('type', SmsTransactionType::Allowance->value)
            ->where('academic_term_id', $term->getKey())
            ->exists();
    }

    /**
     * Allocates the allowance of every school's active academic term. Safe to run any number of times.
     *
     * @return array<string, int>
     */
    public function allocateDue(): array
    {
        $results = [];

        $this->context->runAsPlatform(function () use (&$results): void {
            AcademicTerm::query()->withoutSchoolScope()->where('status', AcademicStatus::Active->value)->with('school')
                ->each(function (AcademicTerm $term) use (&$results): void {
                    if ($term->school === null) {
                        return;
                    }

                    $outcome = $this->allocate($term->school, $term);
                    $results[$outcome] = ($results[$outcome] ?? 0) + 1;
                });
        });

        return $results;
    }
}
