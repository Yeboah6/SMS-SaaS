<?php

use App\Enums\Onboarding\OnboardingSource;
use App\Enums\Onboarding\OnboardingStatus;
use App\Enums\Onboarding\OnboardingStep;
use App\Enums\Onboarding\PlanOption;
use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Enums\Subscriptions\BillingFrequency;
use App\Enums\Subscriptions\SubscriptionStatus;
use App\Models\Access\SchoolInvitation;
use App\Models\Audit\PlatformAuditLog;
use App\Models\Platform\School;
use App\Models\User;
use App\Notifications\Onboarding\OnboardingMail;
use App\Notifications\SchoolInvitationNotification;
use App\Services\Onboarding\SchoolOnboardingService;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = twoSchools();
    seedPlans();
    Notification::fake();
    $this->host = 'http://admin.platform.test/platform';
    $this->super = makePlatformUser();
    $this->payload = [
        'name' => 'Golden Star School', 'code' => 'GSS-001', 'type' => 'private', 'email' => 'info@goldenstar.test',
        'phone' => '+233240000001', 'country' => 'GH', 'region' => 'Ashanti', 'district' => 'Kumasi', 'slug' => 'goldenstar',
        'category' => 'basic', 'education_levels' => ['primary'], 'city' => 'Kumasi', 'address_line' => 'Adum',
    ];
});

function platformSchool(string $code = 'GSS-001'): School
{
    return inPlatform(fn () => School::query()->where('code', $code)->firstOrFail());
}

it('shows the extended creation form with administrator roles and trial plans', function () {
    $this->actingAs($this->super)->get("{$this->host}/schools/create")->assertInertia(fn (Assert $page) => $page->component('platform/schools/create')
        ->where('options.adminRoles', [SchoolRole::Proprietor->value, SchoolRole::Headteacher->value])
        ->where('options.plans', fn ($plans) => collect($plans)->pluck('value')->all() === ['starter', 'standard', 'professional']));
});

it('creates a school with onboarding, invites the administrator and starts a trial through the same services', function () {
    $this->actingAs($this->super)->post("{$this->host}/schools", [...$this->payload, 'admin_email' => 'Head@GoldenStar.test', 'admin_role' => SchoolRole::Headteacher->value, 'plan' => 'standard'])
        ->assertRedirect()->assertSessionHasNoErrors();

    $school = platformSchool();
    $onboarding = onboardingOf($school);
    $invitation = inPlatform(fn () => SchoolInvitation::query()->forSchool($school)->sole());

    expect($onboarding->source)->toBe(OnboardingSource::Platform)
        ->and($onboarding->status)->toBe(OnboardingStatus::NotStarted)
        ->and($onboarding->registered_by)->toBeNull()
        ->and($onboarding->administrator_email)->toBe('head@goldenstar.test')
        ->and($onboarding->isCompleted(OnboardingStep::Plan))->toBeTrue()
        ->and($invitation->email)->toBe('head@goldenstar.test')
        ->and(inPlatform(fn () => $invitation->intendedRole()->first()->name))->toBe(SchoolRole::Headteacher->value)
        ->and(subscriptionOf($school)->status)->toBe(SubscriptionStatus::Trial)
        ->and(subscriptionOf($school)->plan->code)->toBe('standard');

    Notification::assertSentOnDemand(SchoolInvitationNotification::class);
    expect(PlatformAuditLog::query()->where('action', 'platform.school.administrator_invited')->where('school_id', $school->id)->exists())->toBeTrue()
        ->and(PlatformAuditLog::query()->where('action', 'platform.school.administrator_invited')->get()->toJson())->not->toContain('token');
});

it('still creates a school from the minimal Phase 5 form', function () {
    $minimal = collect($this->payload)->except(['category', 'education_levels', 'city', 'address_line'])->all();

    $this->actingAs($this->super)->post("{$this->host}/schools", $minimal)->assertRedirect()->assertSessionHasNoErrors();

    expect(onboardingOf(platformSchool()))->status->toBe(OnboardingStatus::NotStarted)
        ->and(subscriptionOf(platformSchool()))->toBeNull();
});

it('refuses Enterprise trials, unknown roles and trials without subscription permission', function () {
    $this->actingAs($this->super)->post("{$this->host}/schools", [...$this->payload, 'plan' => 'enterprise'])->assertSessionHasErrors('plan');
    $this->post("{$this->host}/schools", [...$this->payload, 'admin_email' => 'a@b.test', 'admin_role' => SchoolRole::Teacher->value])->assertSessionHasErrors('admin_role');

    $support = makePlatformUser(PlatformRole::SupportAdministrator);
    $this->actingAs($support)->post("{$this->host}/schools", $this->payload)->assertForbidden();

    expect(School::query()->where('code', 'GSS-001')->exists())->toBeFalse();
});

it('shows onboarding progress, plan and invitation on the school page', function () {
    $this->actingAs($this->super)->post("{$this->host}/schools", [...$this->payload, 'admin_email' => 'head@goldenstar.test', 'admin_role' => SchoolRole::Proprietor->value]);
    $school = platformSchool();

    $this->get("{$this->host}/schools/{$school->public_id}")->assertInertia(fn (Assert $page) => $page->component('platform/schools/show')
        ->where('onboarding.status', 'not_started')->where('onboarding.source', 'platform')
        ->where('onboarding.invitation.status', 'pending')->where('onboarding.administratorEmail', 'head@goldenstar.test')
        ->has('onboarding.steps', 11)->where('can.assistOnboarding', true)
        ->where('onboarding.outstanding', fn ($items) => collect($items)->contains('School administrator')));

    // Schools created before onboarding have none.
    $this->get("{$this->host}/schools/{$this->fixture['bright']->public_id}")->assertInertia(fn (Assert $page) => $page->where('onboarding', null));
});

it('filters schools by onboarding and subscription state', function () {
    $this->actingAs($this->super)->post("{$this->host}/schools", [...$this->payload, 'plan' => 'starter']);
    $self = registeredSchool()['school'];
    pricePlan('standard', '600.00');
    inSchool($self, fn () => app(SchoolOnboardingService::class)->choosePlan(
        User::query()->findOrFail(onboardingOf($self)->registered_by), planByCode('standard'), PlanOption::Paid, BillingFrequency::Monthly,
    ));
    $get = fn (string $query) => $this->actingAs($this->super)->get("{$this->host}/schools?{$query}");

    $get('onboarding=not_started')->assertInertia(fn (Assert $p) => $p->where('schools.meta.total', 1)->where('schools.data.0.code', 'GSS-001')
        ->where('schools.data.0.onboarding.source', 'platform')->where('schools.data.0.plan', 'Starter')->where('schools.data.0.subscriptionStatus', 'trial'));
    $get('onboarding=in_progress')->assertInertia(fn (Assert $p) => $p->where('schools.meta.total', 1)->where('schools.data.0.name', 'Golden Star Academy'));
    $get('subscription=trial')->assertInertia(fn (Assert $p) => $p->where('schools.meta.total', 1));
    $get('subscription=pending_payment')->assertInertia(fn (Assert $p) => $p->where('schools.meta.total', 1)->where('schools.data.0.name', 'Golden Star Academy'));
    $get('subscription=paid')->assertInertia(fn (Assert $p) => $p->where('schools.meta.total', 0));
    $get('onboarding=completed')->assertInertia(fn (Assert $p) => $p->where('schools.meta.total', 0));
    $get('onboarding=hacked')->assertSessionHasErrors('onboarding');
});

it('resends the administrator invitation through the invitation workflow', function () {
    $this->actingAs($this->super)->post("{$this->host}/schools", [...$this->payload, 'admin_email' => 'head@goldenstar.test', 'admin_role' => SchoolRole::Proprietor->value]);
    $school = platformSchool();

    $this->post("{$this->host}/schools/{$school->public_id}/onboarding/invitation", ['email' => 'head@goldenstar.test', 'role' => SchoolRole::Proprietor->value])->assertSessionHasNoErrors();
    $this->post("{$this->host}/schools/{$school->public_id}/onboarding/invitation", ['email' => 'x@y.test', 'role' => SchoolRole::Teacher->value])->assertSessionHasErrors('role');

    $invitations = inPlatform(fn () => SchoolInvitation::query()->forSchool($school)->where('email', 'head@goldenstar.test')->get());
    expect($invitations->filter(fn ($i) => $i->status->value === 'pending'))->toHaveCount(1)->and($invitations->count())->toBe(2);

    $viewer = makePlatformUser(PlatformRole::SalesAdministrator);
    $this->actingAs($viewer)->post("{$this->host}/schools/{$school->public_id}/onboarding/invitation", ['email' => 'head@goldenstar.test', 'role' => SchoolRole::Proprietor->value])->assertForbidden();
});

it('emails a reminder only when someone has joined, without changing the school', function () {
    $this->actingAs($this->super)->post("{$this->host}/schools", $this->payload);
    $school = platformSchool();

    $this->post("{$this->host}/schools/{$school->public_id}/onboarding/reminder")->assertSessionHasErrors('onboarding');

    $manager = schoolManager($school);
    $before = onboardingOf($school)->only(['status', 'steps']);
    $this->post("{$this->host}/schools/{$school->public_id}/onboarding/reminder")->assertSessionHasNoErrors();

    Notification::assertSentTo($manager, OnboardingMail::class, fn (OnboardingMail $mail) => $mail->kind === 'onboarding_reminder');
    expect(onboardingOf($school)->only(['status', 'steps']))->toEqual($before)
        ->and(PlatformAuditLog::query()->where('action', 'platform.school.onboarding_reminder_sent')->exists())->toBeTrue();
});

it('lets the invited administrator accept, take over the wizard and complete it', function () {
    $this->actingAs($this->super)->post("{$this->host}/schools", [...$this->payload, 'admin_email' => 'head@goldenstar.test', 'admin_role' => SchoolRole::Proprietor->value, 'plan' => 'starter']);
    $school = platformSchool();
    $admin = schoolManager($school);
    $url = schoolUrl($school, '/school');

    $this->actingAs($admin)->get($url)->assertRedirect('/school/onboarding');
    // The platform form leaves the school's details optional, so the wizard starts with them.
    $this->get($url.'/onboarding')->assertRedirect('/school/onboarding/school');
    $this->get($url.'/onboarding/school')->assertOk();
    expect(onboardingOf($school)->status)->toBe(OnboardingStatus::InProgress);

    $this->put($url.'/onboarding/school', registrationPayload(['name' => 'Golden Star School', 'email' => 'info@goldenstar.test']))->assertSessionHasNoErrors();
    $this->put($url.'/onboarding/administrator')->assertSessionHasNoErrors();
    $this->put($url.'/onboarding/identity', ['subdomain' => 'goldenstar'])->assertSessionHasNoErrors();
    $this->post($url.'/settings/academic-years', academicYearPayload())->assertSessionHasNoErrors();
    $this->put($url.'/onboarding/academic')->assertSessionHasNoErrors();
    $this->post($url.'/onboarding/complete')->assertRedirect('/school');

    expect(onboardingOf($school)->status)->toBe(OnboardingStatus::Completed);
    $this->actingAs($this->super)->get("{$this->host}/schools?onboarding=completed")->assertInertia(fn (Assert $p) => $p->where('schools.meta.total', 1));
});

it('keeps the onboarding endpoints off school hosts', function () {
    $school = $this->fixture['bright'];

    $this->actingAs($this->super)->post("http://brightfuture.platform.test/platform/schools/{$school->public_id}/onboarding/reminder")->assertNotFound();
});
