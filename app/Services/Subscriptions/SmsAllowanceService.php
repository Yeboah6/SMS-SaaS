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
use App\Services\Sms\SmsSettings;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Log;

/**
 * The included SMS allowance is allocated once per school and ACADEMIC TERM, never per billing period: a monthly renewal
 * does not touch it. The database refuses a second allowance row for the same school and term.
 *
 * Phase 13: whether trials receive it is part of the platform SMS policy (SmsSettings), and so is what happens to an
 * unused allowance: kept ("carry_over", the Phase 6 behaviour) or expired once its term is no longer the school's
 * active term ("term_end"), which expireDue() does before new allowances are allocated.
 */
class SmsAllowanceService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly EntitlementService $entitlements,
        private readonly SmsWalletService $wallet,
        private readonly SubscriptionHistory $history,
        private readonly AuditLogger $audit,
        private readonly SmsSettings $settings,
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

        if ($subscription->status === SubscriptionStatus::Trial && ! $this->settings->get('allowance_during_trial')) {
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

    /**
     * Phase 13 ("term_end" policy). Expires what is left of every allowance whose term is no longer active. Each
     * allowance expires once (the expiry entry's reference). Returns the number of allowances that had credits left.
     */
    public function expireDue(): int
    {
        $count = 0;

        $this->context->runAsPlatform(function () use (&$count): void {
            SmsWalletTransaction::query()->withoutSchoolScope()
                ->where('type', SmsTransactionType::Allowance->value)
                ->whereNotNull('academic_term_id')
                ->whereNotExists(fn ($q) => $q->from('sms_wallet_transactions as e')->whereColumn('e.school_id', 'sms_wallet_transactions.school_id')
                    ->whereRaw("e.reference = CONCAT('expiry:', sms_wallet_transactions.id)"))
                ->whereExists(fn ($q) => $q->from('academic_terms as t')->whereColumn('t.id', 'sms_wallet_transactions.academic_term_id')
                    ->where('t.status', '!=', AcademicStatus::Active->value))
                ->orderBy('id')
                ->each(function (SmsWalletTransaction $allowance) use (&$count): void {
                    $school = School::query()->find($allowance->school_id);

                    if ($school === null) {
                        return;
                    }

                    $entry = $this->wallet->expireAllowance($school, $allowance);

                    if ($entry !== null && $entry->credits < 0) {
                        $count++;
                        $this->audit->record('platform.subscription.sms_allowance_expired', $entry, [
                            'credits' => -$entry->credits, 'allowance' => $allowance->getKey(), 'academic_term_id' => $allowance->academic_term_id,
                        ], $school);
                    }
                });
        });

        return $count;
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

        if ($this->settings->allowanceExpires()) {
            $expired = $this->expireDue();
            $expired > 0 && $results['expired'] = $expired;
        }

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
