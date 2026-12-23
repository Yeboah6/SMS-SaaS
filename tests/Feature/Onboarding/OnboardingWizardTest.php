<?php

use App\Enums\Onboarding\OnboardingStatus;
use App\Enums\Onboarding\OnboardingStep;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Enums\Subscriptions\BillingActionType;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Audit\PlatformAuditLog;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Subscriptions\SubscriptionBillingAction;
use App\Models\User;
use App\Notifications\Onboarding\OnboardingMail;
use App\Services\Onboarding\SchoolOnboardingService;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = twoSchools();
    seedPlans();
    Notification::fake();
    ['school' => $this->school, 'founder' => $this->founder] = registeredSchool();
    $this->url = schoolUrl($this->school, '/school');
});

/** Finishes the remaining required steps (plan and academic calendar) for the test school. */
function finishRequiredSteps(): void
{
    test()->actingAs(test()->founder)->post(test()->url.'/onboarding/plan', ['plan' => 'starter', 'option' => 'trial'])->assertSessionHasNoErrors();
    test()->post(test()->url.'/settings/academic-years', academicYearPayload())->assertSessionHasNoErrors();
    test()->put(test()->url.'/onboarding/academic')->assertSessionHasNoErrors();
}

it('sends people who can set the school up to the wizard until it is complete', function () {
    $this->actingAs($this->founder)->get($this->url)->assertRedirect('/school/onboarding');
    $this->get($this->url.'/onboarding')->assertRedirect('/school/onboarding/plan');

    $this->get($this->url.'/onboarding/plan')->assertOk()->assertInertia(fn (Assert $page) => $page->component('school/onboarding/step')
        ->where('step', 'plan')->where('status', 'in_progress')
        ->where('steps.0.state', 'completed')->where('steps.2.state', 'current')
        ->where('data.trialAvailable', true)->where('data.subscription', null));
});

it('lets members without the settings permission use the dashboard and keeps them out of the wizard', function () {
    $accountant = User::factory()->create();
    joinSchool($accountant, $this->school, SchoolRole::Accountant);

    $this->actingAs($accountant)->get($this->url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('school/dashboard'));
    $this->get($this->url.'/onboarding/plan')->assertForbidden();
    $this->post($this->url.'/onboarding/complete')->assertForbidden();
    $this->get($this->url.'/settings')->assertForbidden();
});

it('leaves schools created before onboarding existed unaffected', function () {
    $manager = schoolManager($this->fixture['bright']);

    $this->actingAs($manager)->get('http://brightfuture.platform.test/school')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/dashboard')->where('setup', null));
    $this->get('http://brightfuture.platform.test/school/onboarding')->assertRedirect('/school/settings');
});

it('starts the trial through the subscription engine at the plan step and refuses a second trial', function () {
    $this->actingAs($this->founder)->post($this->url.'/onboarding/plan', ['plan' => 'starter', 'option' => 'trial'])
        ->assertRedirect('/school/onboarding/plan')->assertSessionHasNoErrors();

    expect(subscriptionOf($this->school)->status)->toBe(SubscriptionStatus::Trial)
        ->and(onboardingOf($this->school)->isCompleted(OnboardingStep::Plan))->toBeTrue();

    $this->post($this->url.'/onboarding/plan', ['plan' => 'standard', 'option' => 'trial'])->assertSessionHasErrors('plan');
    expect(subscriptionOf($this->school)->plan->code)->toBe('starter');
});

it('creates one payment request for a paid choice, reuses it on retry, and never activates without payment', function () {
    $this->actingAs($this->founder)->post($this->url.'/onboarding/plan', ['plan' => 'standard', 'option' => 'paid', 'billing_frequency' => 'monthly'])
        ->assertSessionHasErrors();

    pricePlan('standard', '600.00');
    $this->post($this->url.'/onboarding/plan', ['plan' => 'standard', 'option' => 'paid', 'billing_frequency' => 'monthly'])->assertSessionHasNoErrors();
    $this->post($this->url.'/onboarding/plan', ['plan' => 'standard', 'option' => 'paid', 'billing_frequency' => 'monthly'])->assertSessionHasNoErrors();

    $actions = inPlatform(fn () => SubscriptionBillingAction::query()->forSchool($this->school)->where('type', BillingActionType::NewSubscription->value)->get());

    expect($actions)->toHaveCount(1)
        ->and((string) $actions->first()->amount)->toBe('600.00')
        ->and(subscriptionOf($this->school)->status)->not->toBe(SubscriptionStatus::Active);

    $this->get($this->url.'/onboarding/plan')->assertInertia(fn (Assert $page) => $page->where('data.pendingInvoice.amount', '600.00'));
});

it('refuses an Enterprise subscription from the school and records the request for the platform instead', function () {
    $this->actingAs($this->founder)->post($this->url.'/onboarding/plan', ['plan' => 'starter', 'option' => 'custom'])->assertSessionHasErrors('option');
    $this->post($this->url.'/onboarding/plan', ['plan' => 'enterprise', 'option' => 'trial'])->assertSessionHasNoErrors();

    expect(subscriptionOf($this->school))->toBeNull()
        ->and(onboardingOf($this->school)->selected_plan_option->value)->toBe('custom');
});

it('checks each step against the real configuration, not the browser', function () {
    $this->actingAs($this->founder)->put($this->url.'/onboarding/academic')->assertSessionHasErrors('step');
    $this->put($this->url.'/onboarding/plan')->assertSessionHasErrors('step');
    $this->put($this->url.'/onboarding/review')->assertSessionHasErrors('step');

    expect(onboardingOf($this->school)->isCompleted(OnboardingStep::Academic))->toBeFalse();
});

it('saves wizard steps, returns to the wizard after creating a calendar, and allows going back', function () {
    $this->actingAs($this->founder)->put($this->url.'/onboarding/school', registrationPayload(['name' => 'Golden Star International', 'country' => 'gh']))
        ->assertRedirect('/school/onboarding/plan');
    expect($this->school->fresh()->name)->toBe('Golden Star International');

    $this->post($this->url.'/settings/academic-years', [...academicYearPayload(), 'return_to' => 'onboarding'])->assertRedirect('/school/onboarding/academic');
    $this->put($this->url.'/onboarding/academic')->assertSessionHasNoErrors();

    // Going back to a completed step shows the saved data.
    $this->get($this->url.'/onboarding/school')->assertInertia(fn (Assert $page) => $page->where('data.information.name', 'Golden Star International'));
});

it('skips optional steps only', function (string $step, bool $skippable) {
    $response = $this->actingAs($this->founder)->post($this->url."/onboarding/{$step}/skip");

    $skippable ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('step');
    expect(onboardingOf($this->school)->isSkipped(OnboardingStep::from($step)))->toBe($skippable);
})->with([
    ['profile', true], ['grading', true], ['attendance', true], ['finance', true], ['notifications', true],
    ['plan', false], ['academic', false], ['school', false], ['identity', false],
]);

it('refuses to complete while required steps are missing', function () {
    $this->actingAs($this->founder)->post($this->url.'/onboarding/complete')->assertSessionHasErrors('step');

    expect(onboardingOf($this->school)->status)->toBe(OnboardingStatus::InProgress)
        ->and($this->school->fresh()->status)->toBe(SchoolStatus::Onboarding);
});

it('re-checks requirements at completion even if a step was marked done earlier', function () {
    finishRequiredSteps();

    // The only academic year disappears behind the wizard's back.
    inSchool($this->school, fn () => AcademicTerm::query()->delete() && AcademicYear::query()->delete());

    $this->post($this->url.'/onboarding/complete')->assertSessionHasErrors('step');
    expect(onboardingOf($this->school)->status)->not->toBe(OnboardingStatus::Completed);
});

it('completes set-up, activates the school, notifies and shows skipped items on the dashboard', function () {
    finishRequiredSteps();

    $this->post($this->url.'/onboarding/complete')->assertRedirect('/school');

    $onboarding = onboardingOf($this->school);
    expect($onboarding->status)->toBe(OnboardingStatus::Completed)
        ->and($onboarding->completed_by)->toBe($this->founder->id)
        ->and($this->school->fresh()->status)->toBe(SchoolStatus::Active)
        // Completion changes neither the subscription nor anyone's permissions.
        ->and(subscriptionOf($this->school)->status)->toBe(SubscriptionStatus::Trial);

    expect(inSchool($this->school, fn () => SchoolAuditLog::query()->where('action', 'onboarding.completed')->exists()))->toBeTrue();
    Notification::assertSentTo($this->founder, OnboardingMail::class, fn (OnboardingMail $mail) => $mail->kind === 'onboarding_completed');

    $this->get($this->url)->assertOk()->assertInertia(fn (Assert $page) => $page->component('school/dashboard')
        ->where('setup.completed', true)->where('setup.reminders', fn ($reminders) => collect($reminders)->pluck('href')->contains('/school/settings/grading')));

    // Completing again is harmless.
    $this->post($this->url.'/onboarding/complete')->assertRedirect('/school');
});

it('never reactivates a suspended school when set-up completes', function () {
    finishRequiredSteps();
    $this->school->forceFill(['status' => SchoolStatus::Suspended])->save();

    inSchool($this->school, fn () => app(SchoolOnboardingService::class)->complete($this->founder));

    expect($this->school->fresh()->status)->toBe(SchoolStatus::Suspended)
        ->and(onboardingOf($this->school)->status)->toBe(OnboardingStatus::Completed);
});

it('marks quiet set-ups abandoned, reminds once, and resumes when the school comes back', function () {
    $this->travel(4)->days();
    $this->artisan('onboarding:process')->assertSuccessful();

    Notification::assertSentTo($this->founder, OnboardingMail::class, fn (OnboardingMail $mail) => $mail->kind === 'onboarding_reminder');
    expect(onboardingOf($this->school)->reminder_sent_at)->not->toBeNull();

    // No second reminder without new activity.
    Notification::fake();
    $this->artisan('onboarding:process')->assertSuccessful();
    Notification::assertNothingSentTo($this->founder);

    $this->travel(30)->days();
    $this->artisan('onboarding:process')->assertSuccessful();
    expect(onboardingOf($this->school))->status->toBe(OnboardingStatus::Abandoned)->abandoned_at->not->toBeNull();

    $this->actingAs($this->founder)->get($this->url.'/onboarding/plan')->assertOk();
    expect(onboardingOf($this->school))->status->toBe(OnboardingStatus::InProgress)->abandoned_at->toBeNull()
        ->and(inSchool($this->school, fn () => SchoolAuditLog::query()->where('action', 'onboarding.resumed')->exists()))->toBeTrue();
});

it('audits step completion and skipping in the school log only', function () {
    $this->actingAs($this->founder)->post($this->url.'/onboarding/grading/skip');

    expect(inSchool($this->school, fn () => SchoolAuditLog::query()->where('action', 'onboarding.step_skipped')->exists()))->toBeTrue()
        ->and(inSchool($this->fixture['bright'], fn () => SchoolAuditLog::query()->where('action', 'onboarding.step_skipped')->exists()))->toBeFalse()
        ->and(PlatformAuditLog::query()->where('action', 'onboarding.step_skipped')->exists())->toBeFalse();
});

it('does not let one school act on another school\'s onboarding', function () {
    $other = registeredSchool(null, ['name' => 'Other School', 'subdomain' => 'otherschool', 'email' => 'other@example.com']);

    // The founder of Golden Star is not a member of the other school.
    $this->actingAs($this->founder)->get(schoolUrl($other['school'], '/school/onboarding/plan'))->assertForbidden();
    $this->post(schoolUrl($other['school'], '/school/onboarding/grading/skip'))->assertForbidden();

    expect(onboardingOf($other['school'])->isSkipped(OnboardingStep::Grading))->toBeFalse();
});
