<?php

namespace App\Http\Controllers\School;

use App\Enums\MembershipStatus;
use App\Enums\Onboarding\OnboardingStatus;
use App\Enums\Onboarding\OnboardingStep;
use App\Enums\Onboarding\PlanOption;
use App\Enums\Permission;
use App\Enums\Subscriptions\BillingFrequency;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsSchoolConfiguration;
use App\Models\Access\SchoolMembership;
use App\Models\Onboarding\SchoolOnboarding;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Services\Configuration\SchoolConfigurationService;
use App\Services\Onboarding\SchoolDomainService;
use App\Services\Onboarding\SchoolOnboardingService;
use App\Services\Subscriptions\SubscriptionPresenter;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * The onboarding wizard of the current school. Each step is validated and saved on its own; required steps are
 * checked against the live configuration before set-up can be completed. Needs school.settings.manage (route).
 */
class OnboardingController extends Controller
{
    use PresentsSchoolConfiguration;

    public function __construct(
        private readonly SchoolOnboardingService $onboarding,
        private readonly SchoolConfigurationService $configuration,
        private readonly SchoolContext $context,
    ) {}

    public function index(): RedirectResponse
    {
        $onboarding = $this->onboarding->current();

        if ($onboarding === null) {
            return redirect('/school/settings');
        }

        return redirect('/school/onboarding/'.$this->onboarding->nextStep($onboarding)->value);
    }

    public function show(Request $request, string $step): Response|RedirectResponse
    {
        $onboarding = $this->onboarding->current();

        if ($onboarding === null) {
            return redirect('/school/settings');
        }

        $this->onboarding->touch($onboarding, $request->user());
        $step = OnboardingStep::from($step);

        return Inertia::render('school/onboarding/step', [
            'step' => $step->value,
            'steps' => $this->onboarding->steps($onboarding),
            'status' => $onboarding->status->value,
            'progress' => $onboarding->progress(),
            'outstanding' => $this->onboarding->outstanding($onboarding),
            'data' => $this->data($request, $step, $onboarding),
            'options' => SchoolConfigurationService::options(),
        ]);
    }

    public function update(Request $request, string $step, SchoolDomainService $domains): RedirectResponse|HttpResponse
    {
        $step = OnboardingStep::from($step);
        $user = $request->user();

        if ($step === OnboardingStep::School) {
            $request->merge(['country' => strtoupper(trim((string) $request->input('country')))]);
        }

        match ($step) {
            OnboardingStep::School => $this->configuration->updateInformation($user, $request->validate(SchoolConfigurationService::informationRules())),
            OnboardingStep::Profile => $this->configuration->updateProfile($user, $request->validate(SchoolConfigurationService::profileRules())),
            OnboardingStep::Attendance, OnboardingStep::Finance, OnboardingStep::Notifications => $this->configuration->updateSettings($user, $this->category($step), $request->all()),
            default => null,
        };

        $moved = null;

        if ($step === OnboardingStep::Identity) {
            $label = $request->validate(['subdomain' => ['required', 'string', 'max:63']])['subdomain'];
            $before = $request->getHost();
            $domain = $domains->change($user, $label);
            $moved = $domain->domain !== $before ? $domain->domain : null;
        }

        $onboarding = $this->onboarding->completeStep($user, $step);
        $next = '/school/onboarding/'.$this->onboarding->nextStep($onboarding)->value;

        // The school now answers on its new address only: continue there (the person signs in on the new host).
        if ($moved !== null) {
            return Inertia::location($domains->url($moved, $next));
        }

        return redirect($next)->with('success', $step->label().' saved.');
    }

    public function skip(Request $request, string $step): RedirectResponse
    {
        $onboarding = $this->onboarding->skipStep($request->user(), OnboardingStep::from($step));

        return redirect('/school/onboarding/'.$this->onboarding->nextStep($onboarding)->value);
    }

    public function plan(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'plan' => ['required', 'string'],
            'option' => ['required', Rule::enum(PlanOption::class)],
            'billing_frequency' => ['nullable', 'required_if:option,paid', Rule::enum(BillingFrequency::class)],
        ]);
        $plan = SubscriptionPlan::query()->where('code', $data['plan'])->where('is_active', true)->firstOrFail();

        $message = $this->onboarding->choosePlan($request->user(), $plan, PlanOption::from($data['option']), BillingFrequency::tryFrom((string) ($data['billing_frequency'] ?? '')));

        return redirect('/school/onboarding/plan')->with('success', $message);
    }

    public function complete(Request $request): RedirectResponse
    {
        $this->onboarding->complete($request->user());

        return redirect('/school')->with('success', 'Set-up complete. Welcome to your school workspace.');
    }

    /**
     * @return array<string, mixed>
     */
    private function data(Request $request, OnboardingStep $step, SchoolOnboarding $onboarding): array
    {
        $school = $this->context->schoolOrFail();
        $user = $request->user();

        return match ($step) {
            OnboardingStep::School => ['information' => $this->configuration->information($school)],
            OnboardingStep::Administrator => [
                'administrators' => SchoolMembership::query()->with('user:id,name,email')->where('status', MembershipStatus::Active->value)->get()
                    ->filter(fn (SchoolMembership $m): bool => $m->user->hasPermissionTo(Permission::SchoolSettingsManage->value))
                    ->map(fn (SchoolMembership $m): array => ['name' => $m->user->name, 'email' => $m->user->email, 'roles' => $m->user->getRoleNames()->values()->all()])->values()->all(),
                'canInvite' => $user->hasPermissionTo(Permission::UsersManage->value),
            ],
            OnboardingStep::Plan => [
                ...$this->onboarding->planState($school),
                'plans' => app(SubscriptionPresenter::class)->selectablePlans(true),
                'trialDays' => (int) config('subscriptions.trial.days'),
                'trialAvailable' => $this->onboarding->trialEligible($school, $onboarding->registeredBy),
                'selection' => ['plan' => $onboarding->selectedPlan?->code, 'option' => $onboarding->selected_plan_option?->value, 'frequency' => $onboarding->selected_billing_frequency?->value],
                'problem' => $onboarding->step(OnboardingStep::Plan)['error'] ?? null,
                'canManage' => $user->hasPermissionTo(Permission::SubscriptionManage->value),
                'frequencies' => array_map(fn (BillingFrequency $f): array => ['value' => $f->value, 'label' => $f->label()], BillingFrequency::cases()),
            ],
            OnboardingStep::Identity => ['domain' => $this->domainSummary($school)],
            OnboardingStep::Profile => ['profile' => $this->configuration->profile($school)],
            OnboardingStep::Academic => ['years' => $this->academicYears()],
            OnboardingStep::Grading => ['systems' => $this->gradingSystems()],
            OnboardingStep::Attendance, OnboardingStep::Finance, OnboardingStep::Notifications => $this->configuration->settings($this->category($step)),
            OnboardingStep::Review => [
                'completed' => $onboarding->status === OnboardingStatus::Completed,
                'canComplete' => $onboarding->outstanding() === [],
            ],
        };
    }

    private function category(OnboardingStep $step): string
    {
        return match ($step) {
            OnboardingStep::Attendance => 'attendance',
            OnboardingStep::Finance => 'finance',
            default => 'notifications',
        };
    }
}
