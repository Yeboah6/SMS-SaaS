<?php

namespace App\Services\Onboarding;

use App\Enums\InvitationStatus;
use App\Enums\MembershipStatus;
use App\Enums\NotificationCategory;
use App\Enums\Onboarding\OnboardingSource;
use App\Enums\Onboarding\OnboardingStatus;
use App\Enums\Onboarding\OnboardingStep;
use App\Enums\Onboarding\PlanOption;
use App\Enums\Payments\InvoiceStatus;
use App\Enums\Permission;
use App\Enums\SchoolStatus;
use App\Enums\Subscriptions\BillingActionType;
use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\UserStatus;
use App\Models\Access\SchoolInvitation;
use App\Models\Access\SchoolMembership;
use App\Models\Onboarding\SchoolOnboarding;
use App\Models\Payments\Invoice;
use App\Models\Platform\School;
use App\Models\Platform\SchoolDomain;
use App\Models\Subscriptions\SchoolSubscription;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\User;
use App\Notifications\Onboarding\OnboardingMail;
use App\Services\Academic\AcademicCalendarService;
use App\Services\Academic\GradingService;
use App\Services\Audit\AuditLogger;
use App\Services\Configuration\SchoolConfigurationService;
use App\Services\Payments\PaymentService;
use App\Services\Platform\PlatformNotifier;
use App\Services\Subscriptions\BillingActionService;
use App\Services\Subscriptions\SubscriptionService;
use App\Services\Tenancy\SchoolContext;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Coordinates a school's set-up. It records progress and checks requirements; the actual work is done by the existing
 * services (subscriptions, academic calendar, grading, configuration, domains). Onboarding status never grants access:
 * subscription entitlements, school status, membership and permissions are checked exactly as before.
 */
class SchoolOnboardingService
{
    public function __construct(
        private readonly SchoolContext $context,
        private readonly SubscriptionService $subscriptions,
        private readonly BillingActionService $billing,
        private readonly AcademicCalendarService $calendar,
        private readonly GradingService $grading,
        private readonly SchoolConfigurationService $configuration,
        private readonly SchoolDomainService $domains,
        private readonly PlatformNotifier $platform,
        private readonly AuditLogger $audit,
    ) {}

    // ---------------------------------------------------------------- creation and lookup

    /**
     * Creates the onboarding record of a new school. Called by SchoolRegistrationService inside the provisioning
     * transaction, in the new school's context.
     *
     * @param  array<int, OnboardingStep>  $completed  steps already done during registration
     * @param  array{plan?: SubscriptionPlan|null, option?: PlanOption|null, frequency?: BillingFrequency|null}  $selection
     */
    public function start(School $school, OnboardingSource $source, ?User $registeredBy, array $completed = [], array $selection = [], ?string $administratorEmail = null): SchoolOnboarding
    {
        $now = now();
        $steps = [];

        foreach ($completed as $step) {
            $steps[$step->value] = ['completed_at' => $now->toIso8601String(), 'by' => $registeredBy?->getKey()];
        }

        $onboarding = (new SchoolOnboarding)->forceFill([
            'school_id' => $school->getKey(),
            'status' => $source === OnboardingSource::SelfRegistration ? OnboardingStatus::InProgress : OnboardingStatus::NotStarted,
            'source' => $source,
            'registered_by' => $source === OnboardingSource::SelfRegistration ? $registeredBy?->getKey() : null,
            'administrator_email' => $administratorEmail,
            'selected_plan_id' => ($selection['plan'] ?? null)?->getKey(),
            'selected_plan_option' => $selection['option'] ?? null,
            'selected_billing_frequency' => $selection['frequency'] ?? null,
            'steps' => $steps,
            'started_at' => $source === OnboardingSource::SelfRegistration ? $now : null,
            'last_activity_at' => $now,
        ]);
        $onboarding->save();

        return $onboarding;
    }

    /** The onboarding of the current school, or null for schools created before onboarding existed. */
    public function current(): ?SchoolOnboarding
    {
        $this->context->schoolOrFail();

        return SchoolOnboarding::query()->first();
    }

    public function currentOrFail(): SchoolOnboarding
    {
        return $this->current() ?? throw ValidationException::withMessages(['onboarding' => 'This school has no set-up to complete.']);
    }

    /** Records activity; a school that comes back to an abandoned or unstarted set-up resumes it. */
    public function touch(SchoolOnboarding $onboarding, User $actor): SchoolOnboarding
    {
        $resumed = $onboarding->status === OnboardingStatus::Abandoned;
        $attributes = ['last_activity_at' => now()];

        if (in_array($onboarding->status, [OnboardingStatus::Abandoned, OnboardingStatus::NotStarted], true)) {
            $attributes += ['status' => OnboardingStatus::InProgress, 'abandoned_at' => null, 'started_at' => $onboarding->started_at ?? now()];
        }

        $onboarding->forceFill($attributes)->save();

        if ($resumed) {
            $this->audit->record('onboarding.resumed', $onboarding, [], null, $actor);
        }

        return $onboarding;
    }

    // ---------------------------------------------------------------- steps

    /**
     * Wizard state of every step: completed, skipped, current (the first one not done) or pending.
     *
     * @return array<int, array{key: string, label: string, required: bool, skippable: bool, state: string}>
     */
    public function steps(SchoolOnboarding $onboarding): array
    {
        $next = $this->nextStep($onboarding);

        return array_map(fn (OnboardingStep $step): array => [
            'key' => $step->value,
            'label' => $step->label(),
            'required' => $step->isRequired(),
            'skippable' => $step->isSkippable(),
            'state' => match (true) {
                $onboarding->isCompleted($step) => 'completed',
                $onboarding->isSkipped($step) => 'skipped',
                $step === $next => 'current',
                default => 'pending',
            },
        ], OnboardingStep::cases());
    }

    public function nextStep(SchoolOnboarding $onboarding): OnboardingStep
    {
        foreach (OnboardingStep::cases() as $step) {
            if ($step !== OnboardingStep::Review && ! $onboarding->isDone($step)) {
                return $step;
            }
        }

        return OnboardingStep::Review;
    }

    /** Marks a step complete once its requirement is really met (it is checked here, not trusted from the browser). */
    public function completeStep(User $actor, OnboardingStep $step): SchoolOnboarding
    {
        $this->authorize($actor);

        if ($step === OnboardingStep::Review) {
            throw ValidationException::withMessages(['step' => 'Use "Complete set-up" to finish.']);
        }

        $onboarding = $this->currentOrFail();

        if (($problem = $this->unmet($step)) !== null) {
            throw ValidationException::withMessages(['step' => $problem]);
        }

        $this->mark($onboarding, $step, 'completed_at', $actor);
        $this->audit->record('onboarding.step_completed', $onboarding, ['step' => $step->value], null, $actor);

        return $onboarding;
    }

    public function skipStep(User $actor, OnboardingStep $step): SchoolOnboarding
    {
        $this->authorize($actor);

        if (! $step->isSkippable()) {
            throw ValidationException::withMessages(['step' => "{$step->label()} is required and cannot be skipped."]);
        }

        $onboarding = $this->currentOrFail();

        if (! $onboarding->isCompleted($step)) {
            $this->mark($onboarding, $step, 'skipped_at', $actor);
            $this->audit->record('onboarding.step_skipped', $onboarding, ['step' => $step->value], null, $actor);
        }

        return $onboarding;
    }

    /**
     * Finishes onboarding when every required step is complete. A school still in the `onboarding` operational state
     * becomes `active`; a suspended or deactivated school is never changed here. Subscription state is untouched.
     */
    public function complete(User $actor): SchoolOnboarding
    {
        $this->authorize($actor);
        $school = $this->context->schoolOrFail();

        $onboarding = DB::transaction(function () use ($actor, $school): SchoolOnboarding {
            $onboarding = SchoolOnboarding::query()->lockForUpdate()->firstOrFail();

            if ($onboarding->status === OnboardingStatus::Completed) {
                return $onboarding;
            }

            // Re-check the live requirements, not only the stored flags.
            $missing = array_filter(OnboardingStep::required(), fn (OnboardingStep $step): bool => ! $onboarding->isCompleted($step) || $this->unmet($step) !== null);

            if ($missing !== []) {
                throw ValidationException::withMessages(['step' => 'Finish these steps first: '.implode(', ', array_map(fn (OnboardingStep $s) => $s->label(), $missing)).'.']);
            }

            $this->mark($onboarding, OnboardingStep::Review, 'completed_at', $actor, save: false);
            $onboarding->forceFill([
                'status' => OnboardingStatus::Completed,
                'completed_at' => now(),
                'completed_by' => $actor->getKey(),
                'abandoned_at' => null,
                'last_activity_at' => now(),
            ])->save();

            $activated = false;
            $locked = School::query()->whereKey($school->getKey())->lockForUpdate()->firstOrFail();

            if ($locked->status === SchoolStatus::Onboarding) {
                $locked->forceFill(['status' => SchoolStatus::Active, 'activated_at' => $locked->activated_at ?? now()])->save();
                $school->setRawAttributes($locked->getAttributes(), true);
                $activated = true;
            }

            $this->audit->record('onboarding.completed', $onboarding, ['school_activated' => $activated, 'optional_skipped' => $this->skippedSteps($onboarding)], null, $actor);

            return $onboarding;
        });

        $url = $this->domains->schoolUrl($school, '/school');
        $managers = $this->managers($school);

        DB::afterCommit(function () use ($school, $url, $managers): void {
            $this->platform->notify(NotificationCategory::SchoolRegistration, 'School set-up completed', "{$school->name} has completed onboarding.", '/platform/schools/'.$school->public_id);
            Notification::send($managers, new OnboardingMail('onboarding_completed', "{$school->name} is set up", [
                "Set-up of {$school->name} is complete. You can now use the school workspace.",
                'Optional settings you skipped can be finished at any time under Settings.',
            ], 'Open the school workspace', $url));
        });

        return $onboarding;
    }

    /** Required steps still missing, as labels (for reminders and the platform view). */
    public function outstanding(SchoolOnboarding $onboarding): array
    {
        return array_map(fn (OnboardingStep $s): string => $s->label(), $onboarding->outstanding());
    }

    /**
     * Why a step cannot be completed yet, or null when its requirement is met.
     */
    public function unmet(OnboardingStep $step): ?string
    {
        $school = $this->context->schoolOrFail();

        return match ($step) {
            OnboardingStep::School => $this->informationComplete($school) ? null : 'Fill in the school information (type, levels, location and contacts) and save it.',
            OnboardingStep::Administrator => SchoolMembership::query()->where('status', MembershipStatus::Active->value)->exists() ? null : 'The school needs an active administrator.',
            OnboardingStep::Plan => $this->planChosen($school) ? null : 'Choose a subscription plan.',
            OnboardingStep::Identity => SchoolDomain::query()->where('school_id', $school->getKey())->primary()->active()->exists() ? null : 'Choose the school\'s subdomain.',
            OnboardingStep::Academic => $this->calendar->hasCalendar() ? null : 'Add an academic year with at least one term.',
            OnboardingStep::Grading => $this->grading->hasSystem() ? null : 'Add a grading system, or skip this step.',
            OnboardingStep::Attendance => $this->configuration->isConfigured('attendance') ? null : 'Save the attendance settings, or skip this step.',
            OnboardingStep::Finance => $this->configuration->isConfigured('finance') ? null : 'Save the financial settings, or skip this step.',
            OnboardingStep::Notifications => $this->configuration->isConfigured('notifications') ? null : 'Save the notification preferences, or skip this step.',
            OnboardingStep::Profile, OnboardingStep::Review => null,
        };
    }

    // ---------------------------------------------------------------- plan

    /**
     * Chooses the school's plan during onboarding, through the Phase 6 subscription service (which authorizes the actor
     * with subscription.manage). Trial: the plan's free trial. Paid: a payment request whose amount comes from the
     * configured price; the plan is only activated by a provider-verified payment (Phase 7). Repeating the same paid
     * choice reuses the open request instead of creating another one. Custom (Enterprise): recorded for the platform.
     */
    public function choosePlan(User $actor, SubscriptionPlan $plan, PlanOption $option, ?BillingFrequency $frequency): string
    {
        $school = $this->context->schoolOrFail();
        $this->authorize($actor);

        if (! $plan->is_active) {
            throw ValidationException::withMessages(['plan' => 'This plan is not available.']);
        }

        if ($plan->has_custom_capacity) {
            $option = PlanOption::Custom;
        } elseif ($option === PlanOption::Custom) {
            throw ValidationException::withMessages(['option' => 'Only the Enterprise plan is arranged with the platform team.']);
        }

        $message = match ($option) {
            PlanOption::Custom => $this->requestCustom($actor, $school, $plan),
            PlanOption::Trial => $this->startTrial($actor, $school, $plan),
            PlanOption::Paid => $this->requestPaid($actor, $school, $plan, $frequency ?? throw ValidationException::withMessages(['frequency' => 'Choose how often to pay.'])),
        };

        $this->recordPlanSelection($actor, $plan, $option, $frequency);

        return $message;
    }

    /**
     * Records the plan choice on the current school's onboarding and completes the plan step. Called after the
     * subscription service accepted the request (by choosePlan, or by the platform when it starts a trial).
     */
    public function recordPlanSelection(User $actor, SubscriptionPlan $plan, PlanOption $option, ?BillingFrequency $frequency, bool $bySchool = true): void
    {
        $onboarding = $this->current();

        if ($onboarding === null) {
            return;
        }

        $onboarding->forceFill([
            'selected_plan_id' => $plan->getKey(),
            'selected_plan_option' => $option,
            'selected_billing_frequency' => $option === PlanOption::Paid ? $frequency : null,
        ]);
        $this->mark($onboarding, OnboardingStep::Plan, 'completed_at', $actor, activity: $bySchool);
        $this->audit->record('onboarding.plan_selected', $onboarding, ['plan' => $plan->code, 'option' => $option->value, 'billing_frequency' => $frequency?->value], null, $actor);
    }

    /** Stores why the plan chosen at registration could not be applied, so the plan step can explain it. */
    public function recordPlanProblem(string $problem): void
    {
        $onboarding = $this->current();

        if ($onboarding !== null) {
            $steps = $onboarding->steps ?? [];
            $steps[OnboardingStep::Plan->value] = ['error' => $problem];
            $onboarding->forceFill(['steps' => $steps])->save();
        }
    }

    /**
     * A school can trial a plan when it has no subscription history (Phase 6 rule), and, for self-registered schools,
     * when the person who registered it has not already trialled another school they registered.
     */
    public function trialEligible(School $school, ?User $founder): bool
    {
        return $this->context->runAsPlatform(function () use ($school, $founder): bool {
            if (SchoolSubscription::query()->where('school_id', $school->getKey())->exists()) {
                return false;
            }

            if ($founder === null) {
                return true;
            }

            $otherSchools = SchoolOnboarding::query()
                ->where('source', OnboardingSource::SelfRegistration->value)
                ->where('registered_by', $founder->getKey())
                ->where('school_id', '!=', $school->getKey())
                ->pluck('school_id');

            return ! SchoolSubscription::query()->whereIn('school_id', $otherSchools)->whereNotNull('trial_started_at')->exists();
        });
    }

    /**
     * Subscription state for the plan step and the platform view.
     *
     * @return array<string, mixed>
     */
    public function planState(School $school): array
    {
        $subscription = SchoolSubscription::query()->forSchool($school)->with('plan')->first();
        $invoice = $subscription === null ? null : Invoice::query()->forSchool($school)
            ->whereIn('status', [InvoiceStatus::Issued->value, InvoiceStatus::Pending->value, InvoiceStatus::Overdue->value])
            ->latest('id')->first();

        return [
            'subscription' => $subscription === null ? null : [
                'status' => $subscription->status->value,
                'plan' => $subscription->plan?->name,
                'planCode' => $subscription->plan?->code,
                'trialEndsAt' => $subscription->trial_ends_at?->toIso8601String(),
                'billingFrequency' => $subscription->billing_frequency?->value,
            ],
            'pendingInvoice' => $invoice === null ? null : [
                'publicId' => $invoice->public_id,
                'number' => $invoice->number,
                'amount' => (string) $invoice->amount,
                'currency' => $invoice->currency,
                'status' => $invoice->status->value,
            ],
            'paymentsAvailable' => app(PaymentService::class)->paymentsAvailable((string) config('subscriptions.currency')),
        ];
    }

    private function startTrial(User $actor, School $school, SubscriptionPlan $plan): string
    {
        $onboarding = $this->current();
        $founder = $onboarding?->source === OnboardingSource::SelfRegistration ? $onboarding->registeredBy : null;

        if (SchoolSubscription::query()->exists()) {
            throw ValidationException::withMessages(['plan' => 'This school already has a subscription. Manage it from the subscription page.']);
        }

        if (! $this->trialEligible($school, $founder)) {
            throw ValidationException::withMessages(['plan' => 'A free trial is not available for this school. Choose a paid subscription instead.']);
        }

        $subscription = $this->subscriptions->startTrial($actor, $school, $plan);

        return "Your {$plan->name} trial runs until {$subscription->trial_ends_at->toFormattedDayDateString()}.";
    }

    private function requestPaid(User $actor, School $school, SubscriptionPlan $plan, BillingFrequency $frequency): string
    {
        $subscription = SchoolSubscription::query()->first();
        $open = $subscription === null ? null : ($this->billing->pending($subscription, BillingActionType::NewSubscription)
            ?? $this->billing->pending($subscription, BillingActionType::Reactivation));

        if ($open !== null && (int) ($open->payload['plan_id'] ?? 0) === $plan->getKey() && ($open->payload['billing_frequency'] ?? null) === $frequency->value) {
            return 'Your payment request is still open. Pay the invoice to activate the plan.';
        }

        $this->subscriptions->subscribe($actor, $school, $plan, $frequency);

        return "{$plan->name} is waiting for payment. It becomes active once the payment provider confirms your payment.";
    }

    private function requestCustom(User $actor, School $school, SubscriptionPlan $plan): string
    {
        $email = $actor->email;

        DB::afterCommit(fn () => $this->platform->notify(
            NotificationCategory::Subscription,
            "{$plan->name} plan requested",
            "{$school->name} asked for the {$plan->name} plan during onboarding. Contact {$email} to arrange terms.",
            '/platform/schools/'.$school->public_id,
        ));

        return "The platform team will contact you to arrange the {$plan->name} plan.";
    }

    private function planChosen(School $school): bool
    {
        if (SchoolSubscription::query()->exists()) {
            return true;
        }

        $onboarding = $this->current();

        return $onboarding?->selected_plan_option === PlanOption::Custom && $onboarding->isCompleted(OnboardingStep::Plan);
    }

    private function informationComplete(School $school): bool
    {
        $info = $this->configuration->information($school);

        foreach (['name', 'category', 'ownership', 'country', 'region', 'district', 'city', 'address_line', 'phone', 'email'] as $key) {
            if (blank($info[$key])) {
                return false;
            }
        }

        return $info['education_levels'] !== [];
    }

    // ---------------------------------------------------------------- platform view and assistance

    /**
     * Onboarding details of any school for the platform school page (platform context). No tenant data is changed.
     *
     * @return array<string, mixed>|null
     */
    public function platformSummary(School $school): ?array
    {
        $onboarding = SchoolOnboarding::query()->forSchool($school)->with(['registeredBy:id,name,email', 'completedBy:id,name,email', 'selectedPlan:id,name,code'])->first();

        if ($onboarding === null) {
            return null;
        }

        $invitation = $onboarding->administrator_email === null ? null : SchoolInvitation::query()->forSchool($school)
            ->where('email', $onboarding->administrator_email)->latest('id')->first();

        return [
            'status' => $onboarding->status->value,
            'source' => $onboarding->source->value,
            'sourceLabel' => $onboarding->source->label(),
            'progress' => $onboarding->progress(),
            'steps' => array_map(fn (array $step): array => [...$step, 'state' => $step['state'] === 'current' ? 'pending' : $step['state']], $this->steps($onboarding)),
            'outstanding' => $this->outstanding($onboarding),
            'plan' => [
                'name' => $onboarding->selectedPlan?->name,
                'option' => $onboarding->selected_plan_option?->value,
                'frequency' => $onboarding->selected_billing_frequency?->value,
                'problem' => $onboarding->step(OnboardingStep::Plan)['error'] ?? null,
            ],
            'registeredBy' => $onboarding->registeredBy?->only(['name', 'email']),
            'administratorEmail' => $onboarding->administrator_email,
            'invitation' => $invitation === null ? null : [
                'status' => $invitation->isExpired() && $invitation->status === InvitationStatus::Pending ? 'expired' : $invitation->status->value,
                'sentAt' => $invitation->created_at->toIso8601String(),
                'expiresAt' => $invitation->expires_at->toIso8601String(),
            ],
            'registeredAt' => $school->created_at->toIso8601String(),
            'startedAt' => $onboarding->started_at?->toIso8601String(),
            'lastActivityAt' => $onboarding->last_activity_at?->toIso8601String(),
            'reminderSentAt' => $onboarding->reminder_sent_at?->toIso8601String(),
            'completedAt' => $onboarding->completed_at?->toIso8601String(),
            'completedBy' => $onboarding->completedBy?->only(['name', 'email']),
            'abandonedAt' => $onboarding->abandoned_at?->toIso8601String(),
        ];
    }

    /** A platform administrator emails the school's administrators a set-up reminder. Returns how many were emailed. */
    public function remind(User $actor, School $school): int
    {
        if (! $this->context->isPlatform() || ! $actor->can('assistOnboarding', $school)) {
            throw new AuthorizationException('You do not have permission to help with school onboarding.');
        }

        $onboarding = SchoolOnboarding::query()->forSchool($school)->first();

        if ($onboarding === null || $onboarding->status === OnboardingStatus::Completed) {
            throw ValidationException::withMessages(['onboarding' => 'This school has no set-up in progress.']);
        }

        $managers = $this->managers($school);

        if ($managers->isEmpty()) {
            throw ValidationException::withMessages(['onboarding' => 'No administrator has joined this school yet. Send the administrator invitation instead.']);
        }

        $missing = $this->outstanding($onboarding);
        Notification::send($managers, new OnboardingMail('onboarding_reminder', "Finish setting up {$school->name}", [
            "Set-up of {$school->name} is not finished yet.",
            ...($missing === [] ? ['Every required step is done: review and complete the set-up.'] : ['Still required: '.implode(', ', $missing).'.']),
        ], 'Continue set-up', $this->domains->schoolUrl($school, '/school/onboarding')));

        $onboarding->forceFill(['reminder_sent_at' => now()])->save();
        $this->audit->record('platform.school.onboarding_reminder_sent', $school, ['recipients' => $managers->count()], $school, $actor);

        return $managers->count();
    }

    // ---------------------------------------------------------------- scheduled processing

    /**
     * Emails a reminder after a quiet spell and marks long-idle set-ups as abandoned. Runs in the platform context.
     *
     * @return array{reminded: int, abandoned: int}
     */
    public function process(?CarbonImmutable $now = null): array
    {
        $now ??= CarbonImmutable::now();
        $result = ['reminded' => 0, 'abandoned' => 0];

        $this->context->runAsPlatform(function () use ($now, &$result): void {
            $open = [OnboardingStatus::InProgress->value, OnboardingStatus::NotStarted->value];

            SchoolOnboarding::query()->with('school')->whereIn('status', $open)
                ->where('last_activity_at', '<', $now->subDays((int) config('onboarding.abandon_after_days')))
                // By id: rows leave the filtered set as they are updated, which offset chunking would skip over.
                ->eachById(function (SchoolOnboarding $onboarding) use (&$result): void {
                    $onboarding->forceFill(['status' => OnboardingStatus::Abandoned, 'abandoned_at' => now()])->save();
                    $this->audit->record('onboarding.abandoned', $onboarding, ['last_activity_at' => $onboarding->last_activity_at->toIso8601String()], $onboarding->school, null);
                    $result['abandoned']++;
                });

            SchoolOnboarding::query()->with('school')->where('status', OnboardingStatus::InProgress->value)
                ->where('last_activity_at', '<', $now->subDays((int) config('onboarding.reminder_after_days')))
                ->where(fn ($q) => $q->whereNull('reminder_sent_at')->orWhereColumn('reminder_sent_at', '<', 'last_activity_at'))
                ->eachById(function (SchoolOnboarding $onboarding) use (&$result): void {
                    $school = $onboarding->school;

                    if ($school === null || ! in_array($school->status, [SchoolStatus::Onboarding, SchoolStatus::Active], true)) {
                        return;
                    }

                    $missing = $this->outstanding($onboarding);
                    Notification::send($this->managers($school), new OnboardingMail('onboarding_reminder', "Finish setting up {$school->name}", [
                        "Set-up of {$school->name} is not finished yet.",
                        ...($missing === [] ? ['Every required step is done: review and complete the set-up.'] : ['Still required: '.implode(', ', $missing).'.']),
                    ], 'Continue set-up', $this->domains->schoolUrl($school, '/school/onboarding')));

                    $onboarding->forceFill(['reminder_sent_at' => now()])->save();
                    $this->audit->record('onboarding.reminder_sent', $onboarding, [], $school, null);
                    $result['reminded']++;
                });
        });

        return $result;
    }

    // ---------------------------------------------------------------- helpers

    /**
     * Active members of the school who can manage its settings.
     *
     * @return Collection<int, User>
     */
    public function managers(School $school): Collection
    {
        if ($this->context->hasSchool() && $this->context->id() !== $school->getKey()) {
            return collect();
        }

        return $this->context->runAs($school, function () use ($school) {
            $ids = SchoolMembership::query()->forSchool($school)->where('status', MembershipStatus::Active->value)->pluck('user_id');

            return User::query()->whereIn('id', $ids)->where('status', UserStatus::Active->value)->get()
                ->filter(fn (User $user): bool => $user->hasPermissionTo(Permission::SchoolSettingsManage->value))
                ->values();
        });
    }

    /**
     * @return array<int, string>
     */
    private function skippedSteps(SchoolOnboarding $onboarding): array
    {
        return array_values(array_map(fn (OnboardingStep $s) => $s->value, array_filter(OnboardingStep::cases(), fn (OnboardingStep $s): bool => $onboarding->isSkipped($s))));
    }

    private function mark(SchoolOnboarding $onboarding, OnboardingStep $step, string $field, User $actor, bool $save = true, bool $activity = true): void
    {
        $steps = $onboarding->steps ?? [];
        $state = $steps[$step->value] ?? [];

        if ($field === 'completed_at') {
            unset($state['skipped_at'], $state['error']);
        }

        $state[$field] = now()->toIso8601String();
        $state['by'] = $actor->getKey();
        $steps[$step->value] = $state;

        $onboarding->forceFill(['steps' => $steps]);

        if ($activity) {
            $onboarding->forceFill(['last_activity_at' => now()]);
        }

        if ($activity && in_array($onboarding->status, [OnboardingStatus::NotStarted, OnboardingStatus::Abandoned], true)) {
            $onboarding->forceFill(['status' => OnboardingStatus::InProgress, 'abandoned_at' => null, 'started_at' => $onboarding->started_at ?? now()]);
        }

        if ($save) {
            $onboarding->save();
        }
    }

    private function authorize(User $actor): void
    {
        $this->context->schoolOrFail();

        if (! $actor->hasPermissionTo(Permission::SchoolSettingsManage->value)) {
            throw new AuthorizationException('You do not have permission to set up this school.');
        }
    }
}
