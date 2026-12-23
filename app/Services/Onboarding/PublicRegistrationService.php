<?php

namespace App\Services\Onboarding;

use App\Enums\Onboarding\PlanOption;
use App\Enums\Onboarding\RegistrationStatus;
use App\Enums\SchoolRole;
use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\UserStatus;
use App\Models\Onboarding\SchoolRegistration;
use App\Models\Platform\School;
use App\Models\Subscriptions\SubscriptionPlan;
use App\Models\User;
use App\Notifications\Onboarding\OnboardingMail;
use App\Services\Configuration\SchoolConfigurationService;
use App\Services\Platform\SchoolRegistrationService;
use App\Services\Subscriptions\PriceResolver;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

/**
 * Public school registration. Nothing is created until the administrator proves control of the email address by
 * opening the emailed link; the response is the same whether or not an account already uses that address, so the
 * form never reveals who has an account. An existing account must sign in with its own password before it is made
 * the administrator of the new school. Prices, roles and school identifiers are never taken from the browser.
 */
class PublicRegistrationService
{
    public const STEPS = ['school', 'administrator', 'plan', 'identity'];

    public function __construct(
        private readonly SchoolContext $context,
        private readonly SchoolDomainService $domains,
        private readonly SchoolRegistrationService $registrations,
        private readonly SchoolOnboardingService $onboarding,
        private readonly PriceResolver $prices,
    ) {}

    /**
     * Rules of one registration step. Signed-in people register as themselves, so they give no email or password.
     *
     * @return array<string, array<int, mixed>>
     */
    public function rules(string $step, ?User $user): array
    {
        return match ($step) {
            'school' => SchoolConfigurationService::informationRules(),
            'administrator' => [
                'first_name' => ['required', 'string', 'max:60'],
                'last_name' => ['required', 'string', 'max:60'],
                'admin_phone' => ['required', 'string', 'max:32', 'regex:/^\+?[0-9 ()-]{7,20}$/'],
                'admin_role' => ['required', Rule::in(array_map(fn (SchoolRole $r) => $r->value, SchoolRegistrationService::ADMINISTRATOR_ROLES))],
                ...($user === null ? [
                    'admin_email' => ['required', 'email:rfc', 'max:255'],
                    'password' => ['required', 'confirmed', Password::defaults()],
                ] : []),
            ],
            'plan' => [
                'plan' => ['required', 'string', Rule::exists('subscription_plans', 'code')->where('is_active', true)],
                'plan_option' => ['required', Rule::enum(PlanOption::class)],
                'billing_frequency' => ['nullable', 'required_if:plan_option,paid', Rule::enum(BillingFrequency::class)],
            ],
            'identity' => ['subdomain' => ['required', 'string', 'max:63']],
            default => throw new \InvalidArgumentException("Unknown registration step [{$step}]."),
        };
    }

    /**
     * Validates one step, including the checks a rule cannot express (subdomain availability, plan and price).
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function validateStep(string $step, array $input, ?User $user): array
    {
        if ($step === 'identity') {
            $input['subdomain'] = strtolower(trim((string) ($input['subdomain'] ?? '')));
        }

        if ($step === 'school') {
            $input['country'] = strtoupper(trim((string) ($input['country'] ?? '')));
        }

        $validator = Validator::make($input, $this->rules($step, $user));
        $validator->after(function ($validator) use ($step, $user): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $data = $validator->getData();

            if ($step === 'identity' && ($problem = $this->domains->problem($data['subdomain'])) !== null) {
                $validator->errors()->add('subdomain', $problem);
            }

            if ($step === 'school' && ($duplicate = $this->duplicate($data)) !== null) {
                $validator->errors()->add('name', $duplicate);
            }

            if ($step === 'plan' && ($problem = $this->planProblem($data, $user)) !== null) {
                $validator->errors()->add('plan_option', $problem);
            }
        });

        $validated = $validator->validate();

        return $step === 'school' ? [...$validated, 'education_levels' => array_values(array_unique($validated['education_levels']))] : $validated;
    }

    /**
     * Validates every step again and starts the registration. A signed-in person with a verified email address is
     * registered at once; anyone else receives a confirmation link.
     *
     * @param  array<string, mixed>  $input
     * @return array{registration: SchoolRegistration, school: School|null}
     */
    public function submit(array $input, ?User $user, ?string $ip): array
    {
        $data = [];

        foreach (self::STEPS as $step) {
            $data = [...$data, ...$this->validateStep($step, $input, $user)];
        }

        $email = strtolower(trim($user?->email ?? $data['admin_email']));
        unset($data['password'], $data['password_confirmation'], $data['admin_email']);
        $token = Str::random(64);

        $registration = DB::transaction(function () use ($data, $email, $token, $user, $input, $ip): SchoolRegistration {
            // An address keeps a few pending registrations at most; a repeat for the same school replaces the old one.
            SchoolRegistration::query()->where('email', $email)->where('status', RegistrationStatus::Pending->value)->lockForUpdate()->get()
                ->filter(fn (SchoolRegistration $old, int $i) => strcasecmp($old->school_name, $data['name']) === 0 || $old->subdomain === $data['subdomain'])
                ->each(fn (SchoolRegistration $old) => $old->forceFill(['status' => RegistrationStatus::Cancelled, 'password_hash' => null])->save());

            $pending = SchoolRegistration::query()->where('email', $email)->where('status', RegistrationStatus::Pending->value)->oldest('id')->get();
            $pending->take(max(0, $pending->count() - (int) config('onboarding.registration.max_pending_per_email') + 1))
                ->each(fn (SchoolRegistration $old) => $old->forceFill(['status' => RegistrationStatus::Cancelled, 'password_hash' => null])->save());

            $registration = (new SchoolRegistration)->forceFill([
                'email' => $email,
                'token_hash' => SchoolRegistration::hashToken($token),
                'school_name' => $data['name'],
                'subdomain' => $data['subdomain'],
                'payload' => $data,
                'password_hash' => $user === null ? Hash::make((string) $input['password']) : null,
                'status' => RegistrationStatus::Pending,
                'expires_at' => now()->addHours((int) config('onboarding.registration.link_ttl_hours')),
                'ip_address' => $ip,
            ]);
            $registration->save();

            return $registration;
        });

        if ($user !== null && $user->hasVerifiedEmail() && strcasecmp($user->email, $email) === 0) {
            return ['registration' => $registration, 'school' => $this->confirm($token, $user)['school']];
        }

        $this->sendLink($registration, $token);

        return ['registration' => $registration, 'school' => null];
    }

    public function find(string $token): ?SchoolRegistration
    {
        return SchoolRegistration::query()->where('token_hash', SchoolRegistration::hashToken($token))->first();
    }

    public function state(?SchoolRegistration $registration): string
    {
        return match (true) {
            $registration === null, $registration->status === RegistrationStatus::Cancelled => 'invalid',
            $registration->status === RegistrationStatus::Completed => 'completed',
            $registration->status === RegistrationStatus::Expired, $registration->isExpired() => 'expired',
            default => 'valid',
        };
    }

    /**
     * Confirms a registration: creates the account (new address) or uses the signed-in owner of the address, then
     * creates the school through SchoolRegistrationService and applies the plan choice through the subscription
     * service. The registration row is locked, so a link used twice never creates two schools.
     *
     * @return array{school: School, user: User, created: bool}
     */
    public function confirm(string $token, ?User $authenticated): array
    {
        [$school, $user, $created, $payload] = DB::transaction(function () use ($token, $authenticated): array {
            $registration = SchoolRegistration::query()->where('token_hash', SchoolRegistration::hashToken($token))->lockForUpdate()->first();
            $state = $this->state($registration);

            if ($state === 'completed' && $authenticated !== null && $registration->user_id === $authenticated->getKey()) {
                return [$registration->school, $authenticated, false, null];
            }

            if ($state !== 'valid') {
                throw ValidationException::withMessages(['registration' => match ($state) {
                    'expired' => 'This registration link has expired. Register again.',
                    'completed' => 'This registration has already been completed. Sign in to continue.',
                    default => 'This registration link is not valid.',
                }]);
            }

            $payload = $registration->payload;

            if (($duplicate = $this->duplicate($payload)) !== null) {
                throw ValidationException::withMessages(['registration' => $duplicate]);
            }

            $existing = User::query()->where('email', $registration->email)->lockForUpdate()->first();
            $created = false;

            if ($existing !== null) {
                if ($authenticated === null || $authenticated->getKey() !== $existing->getKey()) {
                    throw ValidationException::withMessages(['registration' => 'Sign in with the account for '.$registration->email.' to continue.']);
                }

                if (! $existing->isActive()) {
                    throw ValidationException::withMessages(['registration' => 'This account cannot register a school. Contact support.']);
                }

                $user = $existing;

                // Opening the emailed link proves control of the address.
                if (! $user->hasVerifiedEmail()) {
                    $user->forceFill(['email_verified_at' => now()])->save();
                }
            } else {
                if ($authenticated !== null) {
                    throw ValidationException::withMessages(['registration' => 'You are signed in with a different account. Sign out, then open the link again.']);
                }

                $user = (new User)->forceFill([
                    'name' => trim($payload['first_name'].' '.$payload['last_name']),
                    'email' => $registration->email,
                    'phone' => $payload['admin_phone'],
                    'password' => $registration->password_hash,
                    'status' => UserStatus::Active,
                    'email_verified_at' => now(),
                ]);
                $user->save();
                $created = true;
            }

            $school = $this->registrations->registerFromPublic($payload, $user);

            $registration->forceFill([
                'status' => RegistrationStatus::Completed,
                'completed_at' => now(),
                'school_id' => $school->getKey(),
                'user_id' => $user->getKey(),
                'password_hash' => null,
            ])->save();

            return [$school, $user, $created, $payload];
        });

        if ($payload !== null) {
            $this->applyPlan($school, $user, $payload);
            $this->sendWelcome($school, $user);
        }

        return ['school' => $school, 'user' => $user, 'created' => $created];
    }

    /** Expires unconfirmed registrations and forgets their password hashes. */
    public function expireStale(): int
    {
        return SchoolRegistration::query()->where('status', RegistrationStatus::Pending->value)->where('expires_at', '<', now())
            ->update(['status' => RegistrationStatus::Expired->value, 'password_hash' => null, 'updated_at' => now()]);
    }

    /**
     * The plan chosen at registration, applied once the school exists. A choice the engine refuses (for example a
     * price not configured yet, or a trial already used by this person) is kept on the plan step to be resolved there.
     *
     * @param  array<string, mixed>  $payload
     */
    private function applyPlan(School $school, User $user, array $payload): void
    {
        $plan = SubscriptionPlan::query()->where('code', $payload['plan'] ?? '')->first();
        $option = PlanOption::tryFrom((string) ($payload['plan_option'] ?? ''));

        if ($plan === null || $option === null) {
            return;
        }

        $this->context->runAs($school, function () use ($user, $plan, $option, $payload): void {
            try {
                $this->onboarding->choosePlan($user, $plan, $option, BillingFrequency::tryFrom((string) ($payload['billing_frequency'] ?? '')));
            } catch (ValidationException $e) {
                $this->onboarding->recordPlanProblem(collect($e->errors())->flatten()->first() ?? 'The plan could not be applied.');
            }
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function planProblem(array $data, ?User $user): ?string
    {
        $plan = SubscriptionPlan::query()->where('code', $data['plan'])->first();
        $option = PlanOption::from($data['plan_option']);

        if ($plan === null) {
            return 'This plan is not available.';
        }

        if ($plan->has_custom_capacity !== ($option === PlanOption::Custom)) {
            return $plan->has_custom_capacity ? 'The '.$plan->name.' plan is arranged with our team: choose "Talk to us".' : 'Choose the free trial or a paid subscription.';
        }

        if ($option === PlanOption::Paid && $this->prices->plan($plan, BillingFrequency::from($data['billing_frequency'])) === null) {
            return 'Paid subscriptions for this plan are not available yet. Start with the free trial.';
        }

        if ($option === PlanOption::Trial && $user !== null && ! $this->context->runAsPlatform(fn () => $this->founderMayTrial($user))) {
            return 'You have already used a free trial for another school you registered. Choose a paid subscription.';
        }

        return null;
    }

    private function founderMayTrial(User $user): bool
    {
        return ! DB::table('school_onboardings')
            ->join('school_subscriptions', 'school_subscriptions.school_id', '=', 'school_onboardings.school_id')
            ->where('school_onboardings.source', 'self_registration')
            ->where('school_onboardings.registered_by', $user->getKey())
            ->whereNotNull('school_subscriptions.trial_started_at')
            ->exists();
    }

    /**
     * A school with the same official email address, or the same name in the same town, is already registered.
     *
     * @param  array<string, mixed>  $data
     */
    private function duplicate(array $data): ?string
    {
        $email = strtolower(trim((string) $data['email']));

        if (School::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            return 'A school with this official email address is already registered. Ask its administrator for an invitation, or contact support.';
        }

        $sameName = School::query()->whereRaw('LOWER(name) = ?', [strtolower(trim((string) $data['name']))])
            ->whereRaw('LOWER(city) = ?', [strtolower(trim((string) $data['city']))])->exists();

        return $sameName ? 'A school with this name is already registered in '.$data['city'].'. Ask its administrator for an invitation, or contact support.' : null;
    }

    private function sendLink(SchoolRegistration $registration, string $token): void
    {
        $url = route('register.confirm.show', ['token' => $token]);
        $hours = (int) config('onboarding.registration.link_ttl_hours');
        $hasAccount = User::query()->where('email', $registration->email)->exists();

        Notification::route('mail', $registration->email)->notify(new OnboardingMail('registration_link', "Confirm the registration of {$registration->school_name}", $hasAccount ? [
            "Someone asked to register {$registration->school_name} with this email address, which already has an account with us.",
            'If it was you, open the link and sign in with your existing password to finish. The password typed on the registration form is not used.',
        ] : [
            "Thank you for registering {$registration->school_name}.",
            'Open the link to confirm your email address and create the school.',
        ], 'Confirm registration', $url, [
            "The link expires in {$hours} hours. If you did not register a school, ignore this email: nothing has been created.",
        ]));
    }

    private function sendWelcome(School $school, User $user): void
    {
        $url = $this->domains->schoolUrl($school, '/school/onboarding');

        $user->notify(new OnboardingMail('school_registered', "{$school->name} is registered", [
            "{$school->name} has been created and you are its administrator.",
            'Your school address is '.parse_url((string) $url, PHP_URL_HOST).'. Sign in there to finish setting up the school.',
        ], 'Continue set-up', $url));
    }
}
