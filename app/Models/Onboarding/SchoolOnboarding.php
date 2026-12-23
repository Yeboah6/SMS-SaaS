<?php

namespace App\Models\Onboarding;

use App\Enums\Onboarding\OnboardingSource;
use App\Enums\Onboarding\OnboardingStatus;
use App\Enums\Onboarding\OnboardingStep;
use App\Enums\Onboarding\PlanOption;
use App\Enums\Subscriptions\BillingFrequency;
use App\Models\Concerns\BelongsToSchool;
use App\Models\Platform\School;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Set-up progress of one school. `steps` holds, per step key, when it was completed or skipped and by whom.
 * All writes go through SchoolOnboardingService.
 */
class SchoolOnboarding extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => OnboardingStatus::class,
            'source' => OnboardingSource::class,
            'selected_plan_option' => PlanOption::class,
            'selected_billing_frequency' => BillingFrequency::class,
            'steps' => 'array',
            'started_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'reminder_sent_at' => 'datetime',
            'completed_at' => 'datetime',
            'abandoned_at' => 'datetime',
        ];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function registeredBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registered_by');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }

    public function selectedPlan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'selected_plan_id');
    }

    /** @return array<string, mixed> */
    public function step(OnboardingStep $step): array
    {
        return (array) (($this->steps ?? [])[$step->value] ?? []);
    }

    public function isDone(OnboardingStep $step): bool
    {
        $state = $this->step($step);

        return isset($state['completed_at']) || isset($state['skipped_at']);
    }

    public function isCompleted(OnboardingStep $step): bool
    {
        return isset($this->step($step)['completed_at']);
    }

    public function isSkipped(OnboardingStep $step): bool
    {
        return isset($this->step($step)['skipped_at']) && ! $this->isCompleted($step);
    }

    /** @return array<int, OnboardingStep> required steps that are not completed yet */
    public function outstanding(): array
    {
        return array_values(array_filter(OnboardingStep::required(), fn (OnboardingStep $step): bool => ! $this->isCompleted($step)));
    }

    /** Percentage of steps (excluding the final review) completed or deliberately skipped. */
    public function progress(): int
    {
        $steps = array_filter(OnboardingStep::cases(), fn (OnboardingStep $step): bool => $step !== OnboardingStep::Review);
        $done = count(array_filter($steps, fn (OnboardingStep $step): bool => $this->isDone($step)));

        return (int) floor($done * 100 / count($steps));
    }
}
