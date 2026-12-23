<?php

use App\Enums\Onboarding\OnboardingSource;
use App\Enums\Onboarding\OnboardingStatus;
use App\Enums\Onboarding\OnboardingStep;
use App\Enums\Onboarding\PlanOption;
use App\Enums\Onboarding\RegistrationStatus;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Enums\Subscriptions\BillingActionType;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Models\Access\SchoolMembership;
use App\Models\Audit\PlatformAuditLog;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Onboarding\SchoolRegistration;
use App\Models\Platform\School;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\User;
use App\Notifications\Onboarding\OnboardingMail;
use App\Services\Onboarding\SchoolOnboardingService;
use App\Services\Subscriptions\PlanCatalogueService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = twoSchools();
    seedPlans();
    Notification::fake();
});

function registerAndConfirm(array $overrides = [], ?User $as = null): School
{
    $payload = registrationPayload($overrides);
    test()->post(REGISTER_URL, $payload)->assertRedirect(route('register.sent'));
    $token = registrationToken($payload['admin_email']);

    $request = $as ? test()->actingAs($as) : test();
    $request->post(REGISTER_URL."/confirm/{$token}")->assertRedirect(route('register.welcome'));

    return School::query()->where('name', $payload['name'])->firstOrFail();
}

it('shows the registration form on the central host only', function () {
    $this->get(REGISTER_URL)->assertOk()->assertInertia(fn (Assert $page) => $page->component('register/index')
        ->has('plans')->where('suffix', 'platform.test')->where('account', null)
        ->where('plans', fn ($plans) => collect($plans)->every(fn ($plan) => ! array_key_exists('id', (array) $plan))));

    $this->get('http://brightfuture.platform.test/register')->assertNotFound();
});

it('validates each step on the server and keeps a resumable draft without the password', function () {
    $this->post(REGISTER_URL.'/steps/school', ['name' => 'X'])->assertSessionHasErrors(['name', 'category', 'education_levels', 'ownership', 'region', 'city', 'phone', 'email']);

    $this->post(REGISTER_URL.'/steps/school', registrationPayload())->assertSessionHasNoErrors()->assertRedirect();
    $this->post(REGISTER_URL.'/steps/administrator', registrationPayload())->assertSessionHasNoErrors();

    $draft = session('registration.draft');
    expect($draft['name'])->toBe('Golden Star Academy')
        ->and($draft['admin_email'])->toBe('ama@goldenstar.edu.gh')
        ->and($draft)->not->toHaveKey('password')
        ->and($draft)->not->toHaveKey('password_confirmation');

    $this->get(REGISTER_URL)->assertInertia(fn (Assert $page) => $page->where('draft.name', 'Golden Star Academy')->missing('draft.password'));
});

it('rejects weak passwords, unknown roles and mismatched confirmations', function () {
    $this->post(REGISTER_URL.'/steps/administrator', registrationPayload(['password' => 'short', 'password_confirmation' => 'short']))->assertSessionHasErrors('password');
    $this->post(REGISTER_URL.'/steps/administrator', registrationPayload(['password_confirmation' => 'Different-Passw0rd!']))->assertSessionHasErrors('password');
    $this->post(REGISTER_URL.'/steps/administrator', registrationPayload(['admin_role' => SchoolRole::Teacher->value]))->assertSessionHasErrors('admin_role');
    $this->post(REGISTER_URL.'/steps/administrator', registrationPayload(['admin_role' => 'super_admin']))->assertSessionHasErrors('admin_role');
});

it('checks subdomains: format, reserved names, central hosts and existing schools', function (string $label, bool $available) {
    $this->getJson(REGISTER_URL.'/subdomain?q='.$label)->assertOk()->assertJsonPath('available', $available);
})->with([
    ['goldenstar', true],
    ['brightfuture', false],
    ['admin', false],
    ['www', false],
    ['ab', false],
]);

it('normalises what is typed before checking, and refuses malformed subdomains on submit', function () {
    $this->getJson(REGISTER_URL.'/subdomain?q=bad--name')->assertJsonPath('subdomain', 'bad-name');
    $this->getJson(REGISTER_URL.'/subdomain?q=-leading')->assertJsonPath('subdomain', 'leading');

    $this->post(REGISTER_URL.'/steps/identity', ['subdomain' => 'bad--name'])->assertSessionHasErrors('subdomain');
    $this->post(REGISTER_URL.'/steps/identity', ['subdomain' => '-leading'])->assertSessionHasErrors('subdomain');
});

it('suggests a free subdomain when one is taken and refuses it at the identity step', function () {
    $this->getJson(REGISTER_URL.'/subdomain?q=brightfuture')->assertJsonPath('available', false)->assertJsonPath('suggestion', 'brightfuture-2');
    $this->post(REGISTER_URL.'/steps/identity', ['subdomain' => 'brightfuture'])->assertSessionHasErrors('subdomain');
    $this->post(REGISTER_URL.'/steps/identity', ['subdomain' => 'API'])->assertSessionHasErrors('subdomain');
});

it('creates nothing until the emailed link is opened, and stores no plain password', function () {
    $this->post(REGISTER_URL, registrationPayload())->assertRedirect(route('register.sent'));

    expect(User::query()->where('email', 'ama@goldenstar.edu.gh')->exists())->toBeFalse()
        ->and(School::query()->where('name', 'Golden Star Academy')->exists())->toBeFalse();

    $registration = SchoolRegistration::query()->sole();
    $raw = DB::table('school_registrations')->where('id', $registration->id)->first();

    expect($registration->status)->toBe(RegistrationStatus::Pending)
        ->and(Hash::check('Secure-Passw0rd!', $raw->password_hash))->toBeTrue()
        ->and($raw->payload)->not->toContain('Golden Star')
        ->and(json_encode((array) $raw))->not->toContain('Secure-Passw0rd!')
        ->and($registration->payload)->not->toHaveKey('password');

    $token = registrationToken('ama@goldenstar.edu.gh');
    expect($raw->token_hash)->toBe(hash('sha256', $token))->and($raw->token_hash)->not->toBe($token);

    $this->get(route('register.sent'))->assertInertia(fn (Assert $page) => $page->component('register/sent')->where('email', 'ama@goldenstar.edu.gh'));
});

it('registers the school, its administrator, domain, trial and onboarding when the link is confirmed', function () {
    $school = registerAndConfirm();
    $user = User::query()->where('email', 'ama@goldenstar.edu.gh')->sole();

    $this->assertAuthenticatedAs($user);
    expect($user->hasVerifiedEmail())->toBeTrue()
        ->and(Hash::check('Secure-Passw0rd!', $user->password))->toBeTrue()
        ->and($user->name)->toBe('Ama Mensah')
        ->and($school->status)->toBe(SchoolStatus::Onboarding)
        ->and($school->code)->toStartWith('SCH-')
        ->and($school->city)->toBe('Accra')
        ->and(inPlatform(fn () => $school->primaryDomain()->first()->domain))->toBe('goldenstar.platform.test');

    $membership = inPlatform(fn () => SchoolMembership::query()->forSchool($school)->where('user_id', $user->id)->sole());
    expect($membership->status->value)->toBe('active')
        ->and(inSchool($school, fn () => $user->fresh()->hasRole(SchoolRole::Proprietor->value)))->toBeTrue();

    $onboarding = onboardingOf($school);
    expect($onboarding->status)->toBe(OnboardingStatus::InProgress)
        ->and($onboarding->source)->toBe(OnboardingSource::SelfRegistration)
        ->and($onboarding->registered_by)->toBe($user->id)
        ->and($onboarding->isCompleted(OnboardingStep::School))->toBeTrue()
        ->and($onboarding->isCompleted(OnboardingStep::Identity))->toBeTrue()
        ->and($onboarding->isCompleted(OnboardingStep::Plan))->toBeTrue()
        ->and($onboarding->selected_plan_option->value)->toBe('trial');

    $subscription = subscriptionOf($school);
    expect($subscription->status)->toBe(SubscriptionStatus::Trial)->and($subscription->plan->code)->toBe('starter');

    expect(SchoolRegistration::query()->sole())
        ->status->toBe(RegistrationStatus::Completed)
        ->password_hash->toBeNull()
        ->school_id->toBe($school->id);

    expect(PlatformAuditLog::query()->where('action', 'school.registered')->where('school_id', $school->id)->exists())->toBeTrue();
    Notification::assertSentTo($user, OnboardingMail::class, fn (OnboardingMail $mail) => $mail->kind === 'school_registered' && str_contains((string) $mail->url, 'goldenstar.platform.test/school/onboarding'));

    $this->get(route('register.welcome'))->assertInertia(fn (Assert $page) => $page->component('register/welcome')
        ->where('school.address', 'goldenstar.platform.test')->where('plan.subscription.status', 'trial'));
});

it('never creates a second school when the link is used twice', function () {
    $payload = registrationPayload();
    $this->post(REGISTER_URL, $payload);
    $token = registrationToken($payload['admin_email']);

    $this->post(REGISTER_URL."/confirm/{$token}")->assertRedirect(route('register.welcome'));
    $this->post(REGISTER_URL."/confirm/{$token}")->assertRedirect(route('register.welcome'));
    auth()->logout();
    $this->post(REGISTER_URL."/confirm/{$token}")->assertSessionHasErrors('registration');

    expect(School::query()->where('name', 'Golden Star Academy')->count())->toBe(1)
        ->and(User::query()->where('email', $payload['admin_email'])->count())->toBe(1);
});

it('responds the same way for an existing email and never takes over that account', function () {
    $existing = User::factory()->create(['email' => 'ama@goldenstar.edu.gh', 'password' => Hash::make('Original-Passw0rd!')]);

    $newResponse = $this->post(REGISTER_URL, registrationPayload(['admin_email' => 'someone-new@example.com', 'subdomain' => 'goldenstar-two', 'name' => 'Golden Two', 'email' => 'two@example.com']));
    $existingResponse = $this->post(REGISTER_URL, registrationPayload());

    expect($existingResponse->status())->toBe($newResponse->status())
        ->and($existingResponse->headers->get('Location'))->toBe($newResponse->headers->get('Location'));

    $token = registrationToken('ama@goldenstar.edu.gh');

    // Opening the link without signing in as that account creates nothing.
    $this->post(REGISTER_URL."/confirm/{$token}")->assertSessionHasErrors('registration');
    $this->actingAs(User::factory()->create())->post(REGISTER_URL."/confirm/{$token}")->assertSessionHasErrors('registration');
    expect(School::query()->where('name', 'Golden Star Academy')->exists())->toBeFalse();

    // Signed in as the owner of the address, the registration completes with the account's own password unchanged.
    $this->actingAs($existing)->post(REGISTER_URL."/confirm/{$token}")->assertRedirect(route('register.welcome'));

    expect(User::query()->where('email', 'ama@goldenstar.edu.gh')->count())->toBe(1)
        ->and(Hash::check('Original-Passw0rd!', $existing->fresh()->password))->toBeTrue()
        ->and(School::query()->where('name', 'Golden Star Academy')->exists())->toBeTrue();
});

it('asks an existing account to sign in on the confirmation page without revealing anything on the form', function () {
    User::factory()->create(['email' => 'ama@goldenstar.edu.gh']);
    $this->post(REGISTER_URL, registrationPayload());
    $token = registrationToken('ama@goldenstar.edu.gh');

    $this->get(REGISTER_URL."/confirm/{$token}")->assertInertia(fn (Assert $page) => $page->component('register/confirm')
        ->where('state', 'valid')->where('accountExists', true)->where('schoolName', 'Golden Star Academy'));
    expect(session('url.intended'))->toContain("/register/confirm/{$token}");

    $this->get(REGISTER_URL.'/confirm/not-a-real-token')->assertInertia(fn (Assert $page) => $page->where('state', 'invalid')
        ->where('schoolName', null)->where('email', null)->where('accountExists', false));
});

it('rejects expired links and expires stale registrations', function () {
    $this->post(REGISTER_URL, registrationPayload());
    $token = registrationToken('ama@goldenstar.edu.gh');

    $this->travel(49)->hours();

    $this->get(REGISTER_URL."/confirm/{$token}")->assertInertia(fn (Assert $page) => $page->where('state', 'expired'));
    $this->post(REGISTER_URL."/confirm/{$token}")->assertSessionHasErrors('registration');
    $this->artisan('onboarding:process')->assertSuccessful();

    expect(SchoolRegistration::query()->sole())->status->toBe(RegistrationStatus::Expired)->password_hash->toBeNull()
        ->and(School::query()->where('name', 'Golden Star Academy')->exists())->toBeFalse();
});

it('refuses duplicate schools by official email or by name in the same town', function () {
    $this->fixture['bright']->forceFill(['email' => 'office@brightfuture.edu.gh', 'city' => 'Kumasi'])->save();

    $this->post(REGISTER_URL.'/steps/school', registrationPayload(['email' => 'OFFICE@brightfuture.edu.gh']))->assertSessionHasErrors('name');
    $this->post(REGISTER_URL.'/steps/school', registrationPayload(['name' => 'Bright Future Academy', 'city' => 'kumasi']))->assertSessionHasErrors('name');
    $this->post(REGISTER_URL.'/steps/school', registrationPayload(['name' => 'Bright Future Academy', 'city' => 'Tamale']))->assertSessionHasNoErrors();
});

it('replaces an earlier pending registration of the same school instead of piling them up', function () {
    $this->post(REGISTER_URL, registrationPayload());
    $first = registrationToken('ama@goldenstar.edu.gh');
    $this->post(REGISTER_URL, registrationPayload());

    expect(SchoolRegistration::query()->where('status', 'pending')->count())->toBe(1)
        ->and(SchoolRegistration::query()->where('status', 'cancelled')->count())->toBe(1);

    $this->post(REGISTER_URL."/confirm/{$first}")->assertSessionHasErrors('registration');
});

it('ignores identifiers, prices and roles supplied by the browser', function () {
    $school = registerAndConfirm(['school_id' => $this->fixture['bright']->id, 'price' => '1.00', 'amount' => '0.01', 'role' => 'super_admin', 'status' => 'active']);
    $user = User::query()->where('email', 'ama@goldenstar.edu.gh')->sole();

    expect($school->id)->not->toBe($this->fixture['bright']->id)
        ->and($school->status)->toBe(SchoolStatus::Onboarding)
        ->and(inPlatform(fn () => SchoolMembership::query()->forSchool($this->fixture['bright'])->where('user_id', $user->id)->exists()))->toBeFalse()
        ->and(inPlatform(fn () => $user->fresh()->roles()->count()))->toBe(0);
});

it('rate limits registration submissions per email address', function () {
    foreach (range(1, 3) as $i) {
        $this->post(REGISTER_URL, registrationPayload(['name' => "Golden Star {$i}", 'subdomain' => "goldenstar{$i}", 'email' => "office{$i}@example.com"]))->assertRedirect();
    }

    $this->post(REGISTER_URL, registrationPayload(['name' => 'Golden Star 4', 'subdomain' => 'goldenstar4', 'email' => 'office4@example.com']))->assertTooManyRequests();
});

it('requires a CSRF token for registration outside tests', function () {
    $middleware = collect(app('router')->getRoutes()->getByName('register.store')->gatherMiddleware());

    expect($middleware)->toContain('web')->and($middleware->contains(fn ($m) => str_contains((string) $m, 'throttle:school-registration')))->toBeTrue();
});

describe('plan choice at registration', function () {
    it('offers a paid plan only when a price is configured and creates a payment request, not an active plan', function () {
        $this->post(REGISTER_URL.'/steps/plan', registrationPayload(['plan_option' => 'paid', 'billing_frequency' => 'monthly']))->assertSessionHasErrors('plan_option');

        pricePlan('standard', '600.00');
        $school = registerAndConfirm(['plan' => 'standard', 'plan_option' => 'paid', 'billing_frequency' => 'monthly']);

        $subscription = subscriptionOf($school);
        $action = inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($school)->sole());

        expect($subscription->status)->not->toBe(SubscriptionStatus::Active)
            ->and($action->type)->toBe(BillingActionType::NewSubscription)
            ->and((string) $action->amount)->toBe('600.00')
            ->and(onboardingOf($school)->selected_plan_option->value)->toBe('paid');
    });

    it('requires "talk to us" for Enterprise and never starts a self-service Enterprise subscription', function () {
        $this->post(REGISTER_URL.'/steps/plan', registrationPayload(['plan' => 'enterprise', 'plan_option' => 'trial']))->assertSessionHasErrors('plan_option');
        $this->post(REGISTER_URL.'/steps/plan', registrationPayload(['plan' => 'starter', 'plan_option' => 'custom']))->assertSessionHasErrors('plan_option');

        $school = registerAndConfirm(['plan' => 'enterprise', 'plan_option' => 'custom']);

        expect(subscriptionOf($school))->toBeNull()
            ->and(onboardingOf($school)->selected_plan_option->value)->toBe('custom')
            ->and(onboardingOf($school)->isCompleted(OnboardingStep::Plan))->toBeTrue();
    });

    it('allows one free trial per founder across self-registered schools', function () {
        registerAndConfirm();
        $founder = User::query()->where('email', 'ama@goldenstar.edu.gh')->sole();

        $this->actingAs($founder)->post(REGISTER_URL.'/steps/plan', registrationPayload(['name' => 'Second School']))->assertSessionHasErrors('plan_option');

        // Even if the check were bypassed, the onboarding service refuses the trial and records why.
        $second = registeredSchool($founder, ['name' => 'Second School', 'subdomain' => 'secondschool', 'email' => 'second@example.com'])['school'];
        $error = inSchool($second, function () use ($founder) {
            try {
                app(SchoolOnboardingService::class)->choosePlan($founder, planByCode('starter'), PlanOption::Trial, null);
            } catch (ValidationException $e) {
                return $e->errors();
            }

            return null;
        });

        expect($error)->toHaveKey('plan')->and(subscriptionOf($second))->toBeNull();
    });

    it('keeps the plan problem on the plan step when the engine refuses the choice', function () {
        pricePlan('standard', '600.00');
        $this->post(REGISTER_URL, registrationPayload(['plan' => 'standard', 'plan_option' => 'paid', 'billing_frequency' => 'monthly']));
        $token = registrationToken('ama@goldenstar.edu.gh');

        // The price is withdrawn between registration and confirmation.
        inPlatform(fn () => app(PlanCatalogueService::class)->setPrices(subscriptionAdmin(), planByCode('standard'), ['monthly' => null, 'termly' => null]));
        $this->post(REGISTER_URL."/confirm/{$token}")->assertRedirect(route('register.welcome'));

        $school = School::query()->where('name', 'Golden Star Academy')->sole();
        expect(subscriptionOf($school))->toBeNull()
            ->and(onboardingOf($school)->isCompleted(OnboardingStep::Plan))->toBeFalse()
            ->and(onboardingOf($school)->step(OnboardingStep::Plan)['error'] ?? null)->not->toBeNull();
    });
});

it('records no passwords or tokens in audit logs', function () {
    registerAndConfirm();

    $logs = json_encode(inPlatform(fn () => [SchoolAuditLog::withoutSchoolScope()->get()->toArray(), PlatformAuditLog::all()->toArray()]));

    expect($logs)->not->toContain('Secure-Passw0rd!')->and($logs)->not->toContain('password_hash');
});
