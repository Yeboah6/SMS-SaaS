<?php

use App\Enums\Onboarding\OnboardingStep;
use App\Enums\SchoolRole;
use App\Http\Middleware\HandleInertiaRequests;
use App\Models\Audit\PlatformAuditLog;
use App\Models\Communication\Announcement;
use App\Models\Communication\AnnouncementRecipient;
use App\Models\Onboarding\SchoolOnboarding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Loading pages early. The heavier pages show first and load their slower data in a second request (Inertia deferred
| props) that passes the same route, middleware and permission checks. Menu links may prefetch a page's data before the
| click completes; GET routes that record something when they are opened refuse prefetches (RefusePrefetch), so nothing
| is marked read, audited, checked or exported until the page is really opened.
*/

/** The headers of an Inertia visit, as the browser sends them; with `prefetch`, of an Inertia prefetch. */
function inertiaHeaders(bool $prefetch = false): array
{
    $headers = ['X-Inertia' => 'true', 'X-Requested-With' => 'XMLHttpRequest', 'X-Inertia-Version' => (string) app(HandleInertiaRequests::class)->version(Request::create('/'))];

    return $prefetch ? $headers + ['Purpose' => 'prefetch'] : $headers;
}

it('lists exactly the GET routes that refuse prefetches', function () {
    $guarded = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route) => in_array('no.prefetch', $route->gatherMiddleware(), true))
        ->map(fn ($route) => $route->getName())->sort()->values()->all();

    expect($guarded)->toBe([
        'platform.activity.export', 'platform.analytics.export', 'platform.schools.show',
        'portal.inbox.show', 'portal.payments.return',
        'school.audit.export', 'school.billing.payments.return', 'school.finance.online-payments.return', 'school.finance.reports.export',
        'school.inbox.show', 'school.inventory.reports.export', 'school.onboarding.show', 'school.reports.export', 'school.students.export',
    ]);
});

it('marks an announcement read only when it is opened, never when it is prefetched', function () {
    $f = portalSchools();
    $admin = schoolManager($f['bright'], SchoolRole::SchoolAdministrator);
    $this->actingAs($admin)->post(BRIGHT_SCHOOL.'/communication/announcements', [
        'title' => 'Sports day', 'body' => 'Sports day is on Friday.', 'category' => 'event',
        'is_important' => false, 'send_email' => false, 'audiences' => ['parents'], 'targets' => [],
    ])->assertSessionHasNoErrors();
    $announcement = inSchool($f['bright'], fn () => Announcement::query()->latest('id')->firstOrFail());
    $this->actingAs($admin)->post(BRIGHT_SCHOOL."/communication/announcements/{$announcement->public_id}/publish")->assertSessionHasNoErrors();
    $url = BRIGHT_PORTAL.'/announcements/'.$announcement->public_id;
    $readAt = fn () => inSchool($f['bright'], fn () => AnnouncementRecipient::query()->where('announcement_id', $announcement->id)->where('user_id', $f['parentA']->id)->value('read_at'));

    // An Inertia prefetch: refused, with the page's address so that using the link opens it normally.
    $this->actingAs($f['parentA'])->get($url, inertiaHeaders(prefetch: true))
        ->assertStatus(409)->assertHeader('X-Inertia-Location', $url)->assertHeader('Cache-Control', 'no-store, private')->assertContent('');
    // A browser prefetch (or prerender) of the address: refused too, without an Inertia location.
    $this->get($url, ['Sec-Purpose' => 'prefetch;prerender'])->assertStatus(409)->assertHeaderMissing('X-Inertia-Location');
    expect($readAt())->toBeNull();

    // Opening it (the same Inertia request without the prefetch header) shows it and marks it read.
    $this->get($url, inertiaHeaders())->assertOk()
        ->assertJsonPath('component', 'portal/announcements/show')->assertJsonPath('props.announcement.read', true);
    expect($readAt())->not->toBeNull();
});

it('records onboarding progress only when a step is opened, never when it is prefetched', function () {
    twoSchools();
    seedPlans();
    Notification::fake();
    ['school' => $school, 'founder' => $founder] = registeredSchool();
    $step = schoolUrl($school, '/school/onboarding/'.OnboardingStep::Profile->value);
    $record = fn () => inSchool($school, fn () => SchoolOnboarding::query()->firstOrFail());
    $before = $record();

    $this->travel(5)->minutes();
    $this->actingAs($founder)->get($step, inertiaHeaders(prefetch: true))->assertStatus(409)->assertHeader('X-Inertia-Location', $step);
    expect($record()->last_activity_at?->toIso8601String())->toBe($before->last_activity_at?->toIso8601String())
        ->and($record()->status)->toBe($before->status);

    $this->get($step, inertiaHeaders())->assertOk()->assertJsonPath('component', 'school/onboarding/step');
    expect($record()->last_activity_at->isAfter($before->last_activity_at ?? now()->subYear()))->toBeTrue();
});

it('audits a view of private school details only when the page is opened, never when it is prefetched', function () {
    $schools = twoSchools();
    $url = 'http://admin.platform.test/platform/schools/'.$schools['bright']->public_id;
    $views = fn () => inPlatform(fn () => PlatformAuditLog::query()->where('action', 'platform.school.details_viewed')->count());

    $this->actingAs(makePlatformUser())->get($url, inertiaHeaders(prefetch: true))->assertStatus(409)->assertHeader('X-Inertia-Location', $url);
    expect($views())->toBe(0);

    $this->get($url, inertiaHeaders())->assertOk()->assertJsonPath('component', 'platform/schools/show');
    expect($views())->toBe(1);
});

it('serves an ordinary page to a prefetch, with the same permission checks', function () {
    $f = portalSchools();
    $teacher = teacherAccount($f['bright'], makeTeacher($f['bright'], $f['owner'], 'Esther', 'Adjei'));

    $this->actingAs($f['owner'])->get(BRIGHT_SCHOOL.'/students', inertiaHeaders(prefetch: true))
        ->assertOk()->assertJsonPath('component', 'school/students/index');
    $this->actingAs($teacher)->get(BRIGHT_SCHOOL.'/finance/invoices', inertiaHeaders(prefetch: true))->assertForbidden();
});

it('sends the dashboards first and their slower data in a second request through the same checks', function () {
    $f = portalSchools();
    $teacher = teacherAccount($f['bright'], makeTeacher($f['bright'], $f['owner'], 'Esther', 'Adjei'));

    // The first response lists what follows and leaves it out.
    $first = $this->actingAs($f['owner'])->get(BRIGHT_SCHOOL, inertiaHeaders())->assertOk();
    expect($first->json('deferredProps.default'))->toEqualCanonicalizing(['attendance', 'upcoming', 'summary', 'announcements'])
        ->and(array_keys($first->json('props')))->not->toContain('summary', 'attendance', 'upcoming', 'announcements')
        ->and($first->json('props.academic.can.viewAttendance'))->toBeTrue();
    $this->get(BRIGHT_SCHOOL.'/finance', inertiaHeaders())->assertOk()->assertJsonPath('deferredProps.default', ['dashboard'])->assertJsonMissingPath('props.dashboard');

    // The second request returns only the deferred data.
    $this->get(BRIGHT_SCHOOL, inertiaHeaders() + ['X-Inertia-Partial-Component' => 'school/dashboard', 'X-Inertia-Partial-Data' => 'attendance,upcoming,summary,announcements'])
        ->assertOk()->assertJsonPath('props.summary.students.total', 3)->assertJsonMissingPath('props.academic')->assertJsonMissingPath('props.auth');

    // It passes the same checks as the page: a teacher is sent to the portal, and the finance figures stay closed.
    $this->actingAs($teacher)->get(BRIGHT_SCHOOL, inertiaHeaders() + ['X-Inertia-Partial-Component' => 'school/dashboard', 'X-Inertia-Partial-Data' => 'summary'])
        ->assertRedirect('/portal');
    $this->actingAs($teacher)->get(BRIGHT_SCHOOL.'/finance', inertiaHeaders() + ['X-Inertia-Partial-Component' => 'school/finance/dashboard', 'X-Inertia-Partial-Data' => 'dashboard'])
        ->assertForbidden();
});

it('keeps the subscription overview and plan actions in the first response and loads usage and history afterwards', function () {
    $schools = twoSchools();
    seedPlans();
    pricePlan('starter', '300.00');
    $subscription = activeSubscription($schools['bright']);
    $manager = schoolManager($schools['bright']);

    $this->actingAs($manager)->get('http://brightfuture.platform.test/school/subscription')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/subscription/index')
            ->where('subscription.status', 'active')->has('entitlements')->has('changes')->has('billingActions', 1)->has('plans')
            ->missing('capacity')->missing('sms')->missing('periods')->missing('addons')->missing('events')->missing('purchasableAddons')
            ->loadDeferredProps(fn (Assert $deferred) => $deferred->has('capacity')->has('sms')->has('periods')->has('addons')
                ->where('events', fn ($events) => count($events) >= 1)->has('purchasableAddons')));

    // The platform's subscription page still receives everything at once.
    $this->actingAs(makePlatformUser())->get("http://admin.platform.test/platform/subscriptions/{$subscription->public_id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('platform/subscriptions/show')
            ->has('subscription')->has('capacity')->has('sms')->has('periods')->has('addons')->has('events')->has('changes')->has('billingActions', 1));
});
