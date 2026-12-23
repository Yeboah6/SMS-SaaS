<?php

namespace App\Http\Controllers\Onboarding;

use App\Enums\Onboarding\OnboardingStep;
use App\Enums\SchoolRole;
use App\Enums\Subscriptions\BillingFrequency;
use App\Http\Controllers\Controller;
use App\Models\Access\SchoolMembership;
use App\Models\Onboarding\SchoolOnboarding;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Configuration\SchoolConfigurationService;
use App\Services\Onboarding\PublicRegistrationService;
use App\Services\Onboarding\SchoolDomainService;
use App\Services\Onboarding\SchoolOnboardingService;
use App\Services\Platform\PlatformSettings;
use App\Services\Platform\SchoolRegistrationService;
use App\Services\Subscriptions\SubscriptionPresenter;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Public school registration on the central platform hosts. Steps are validated one at a time and kept in the session
 * (never the password); the final submission validates everything again on the server.
 */
class RegistrationController extends Controller
{
    private const DRAFT = 'registration.draft';

    public function __construct(private readonly PublicRegistrationService $registration) {}

    public function show(Request $request, SubscriptionPresenter $presenter, PlatformSettings $settings): Response
    {
        $user = $request->user();

        return Inertia::render('register/index', [
            'draft' => $request->session()->get(self::DRAFT, []),
            'account' => $user ? ['name' => $user->name, 'email' => $user->email, 'verified' => $user->hasVerifiedEmail()] : null,
            'options' => [
                ...SchoolConfigurationService::options(),
                'adminRoles' => array_map(fn (SchoolRole $r) => $r->value, SchoolRegistrationService::ADMINISTRATOR_ROLES),
                'frequencies' => array_map(fn (BillingFrequency $f): array => ['value' => $f->value, 'label' => $f->label()], BillingFrequency::cases()),
            ],
            'plans' => $presenter->selectablePlans(true),
            'trialDays' => (int) config('subscriptions.trial.days'),
            'suffix' => config('tenancy.school_domain_suffix'),
            'defaults' => ['country' => $settings->get('regional.default_country')],
        ]);
    }

    /** Validates one step and saves it in the session draft, so the form can be resumed. */
    public function validateStep(Request $request, string $step): RedirectResponse
    {
        $data = $this->registration->validateStep($step, $request->all(), $request->user());
        unset($data['password'], $data['password_confirmation']);

        $request->session()->put(self::DRAFT, [...$request->session()->get(self::DRAFT, []), ...$data]);

        return back(303);
    }

    /** Availability of a subdomain (domains are public, so this reveals nothing private). */
    public function subdomain(Request $request, SchoolDomainService $domains): JsonResponse
    {
        $label = $domains->normalize((string) $request->query('q', ''));
        $problem = $domains->problem($label);

        return response()->json([
            'subdomain' => $label,
            'host' => $domains->host($label),
            'available' => $problem === null,
            'message' => $problem,
            'suggestion' => $problem !== null && strlen($label) >= SchoolDomainService::MIN_LENGTH ? $domains->suggest($label) : null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $result = $this->registration->submit($request->all(), $request->user(), $request->ip());
        $request->session()->forget(self::DRAFT);

        if ($result['school'] !== null) {
            $request->session()->put('registration.school', $result['school']->public_id);

            return redirect()->route('register.welcome');
        }

        $request->session()->put('registration.sent_to', $result['registration']->email);

        return redirect()->route('register.sent');
    }

    public function sent(Request $request): Response|RedirectResponse
    {
        $email = $request->session()->get('registration.sent_to');

        if ($email === null) {
            return redirect()->route('register.show');
        }

        return Inertia::render('register/sent', [
            'email' => $email,
            'hours' => (int) config('onboarding.registration.link_ttl_hours'),
        ]);
    }

    /** The emailed link. Only the holder of the link (who controls the inbox) sees what it is for. */
    public function confirmShow(Request $request, string $token, SchoolDomainService $domains): Response
    {
        $registration = $this->registration->find($token);
        $state = $this->registration->state($registration);
        $user = $request->user();
        $accountExists = $state === 'valid' && User::query()->where('email', $registration->email)->exists();

        if ($accountExists && $user === null) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return Inertia::render('register/confirm', [
            'token' => $token,
            'state' => $state,
            'schoolName' => $state === 'valid' ? $registration->school_name : null,
            'address' => $state === 'valid' ? $domains->host($registration->subdomain) : null,
            'email' => $state === 'valid' ? $registration->email : null,
            'accountExists' => $accountExists,
            'signedInAs' => $user?->email,
        ]);
    }

    public function confirm(Request $request, string $token): RedirectResponse
    {
        $result = $this->registration->confirm($token, $request->user());

        if ($result['created'] || Auth::id() !== $result['user']->getKey()) {
            Auth::login($result['user']);
            $request->session()->regenerate();
        }

        $request->session()->put('registration.school', $result['school']->public_id);

        return redirect()->route('register.welcome');
    }

    /** After registration: where the school lives and what happened with the plan. */
    public function welcome(Request $request, SchoolContext $context, SchoolDomainService $domains, SchoolOnboardingService $onboarding): Response|RedirectResponse
    {
        $publicId = $request->session()->get('registration.school');
        $school = $publicId ? School::query()->where('public_id', $publicId)->first() : null;
        $user = $request->user();

        $member = $school !== null && $context->runAsPlatform(fn () => SchoolMembership::query()->forSchool($school)->where('user_id', $user->getKey())->exists());

        if (! $member) {
            return redirect()->route('register.show');
        }

        [$state, $record] = $context->runAs($school, fn () => [$onboarding->planState($school), SchoolOnboarding::query()->with('selectedPlan')->first()]);

        return Inertia::render('register/welcome', [
            'school' => ['name' => $school->name, 'address' => parse_url((string) $domains->schoolUrl($school), PHP_URL_HOST)],
            'continueUrl' => $domains->schoolUrl($school, '/school/onboarding'),
            'plan' => [
                ...$state,
                'selected' => $record?->selectedPlan?->name,
                'option' => $record?->selected_plan_option?->value,
                'problem' => $record?->step(OnboardingStep::Plan)['error'] ?? null,
            ],
        ]);
    }
}
