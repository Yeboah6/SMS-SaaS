<?php

use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Enums\SchoolStatus;
use App\Models\Academic\AcademicYear;
use App\Models\Access\SchoolMembership;
use App\Models\Audit\PlatformAuditLog;
use App\Models\Platform\School;
use App\Models\Platform\SchoolDomain;
use App\Models\Platform\SchoolProfile;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->host = 'http://admin.platform.test/platform';
    $this->super = makePlatformUser();
    $this->payload = [
        'name' => 'Golden Star School', 'code' => 'GSS-001', 'type' => 'private', 'email' => 'info@goldenstar.test',
        'phone' => '+233240000001', 'country' => 'GH', 'region' => 'Ashanti', 'district' => 'Kumasi', 'slug' => 'goldenstar',
    ];
});

it('lists schools with server-side pagination', function () {
    inPlatform(fn () => School::factory()->count(20)->create());

    $this->actingAs($this->super)->get("{$this->host}/schools")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('platform/schools/index')->has('schools.data', 15)->where('schools.meta.total', 22)->where('schools.meta.lastPage', 2));

    $this->actingAs($this->super)->get("{$this->host}/schools?page=2")
        ->assertInertia(fn (Assert $page) => $page->has('schools.data', 7)->where('schools.meta.currentPage', 2));
});

it('searches, filters and sorts schools', function () {
    inPlatform(function () {
        School::query()->update(['type' => 'private']);
        School::factory()->suspended()->create(['name' => 'Zebra Academy', 'slug' => 'zebra', 'code' => 'ZEB-1', 'type' => 'private']);
        School::factory()->create(['name' => 'Mango School', 'slug' => 'mango', 'type' => 'public', 'created_at' => now()->subYear()]);
    });
    $get = fn (string $query) => $this->actingAs($this->super)->get("{$this->host}/schools?{$query}");

    $get('q=zebra')->assertInertia(fn (Assert $p) => $p->where('schools.meta.total', 1)->where('schools.data.0.name', 'Zebra Academy'));
    $get('q=ZEB-1')->assertInertia(fn (Assert $p) => $p->where('schools.meta.total', 1));
    $get('status=suspended')->assertInertia(fn (Assert $p) => $p->where('schools.meta.total', 1));
    $get('type=public')->assertInertia(fn (Assert $p) => $p->where('schools.meta.total', 1)->where('schools.data.0.name', 'Mango School'));
    $get('to='.now()->subMonths(6)->toDateString())->assertInertia(fn (Assert $p) => $p->where('schools.meta.total', 1));
    $get('sort=name&dir=asc')->assertInertia(fn (Assert $p) => $p->where('schools.data.0.name', fn ($name) => $name !== null));
    $get('sort=password&dir=asc')->assertSessionHasErrors('sort');
    $get('status=hacked')->assertSessionHasErrors('status');
});

it('creates a school with its subdomain, profile, roles and an audit entry', function () {
    $this->actingAs($this->super)->post("{$this->host}/schools", $this->payload)->assertRedirect();

    $school = inPlatform(fn () => School::where('code', 'GSS-001')->firstOrFail());

    expect($school->status)->toBe(SchoolStatus::Onboarding)
        ->and($school->slug)->toBe('goldenstar')
        ->and($school->currency)->toBe('GHS')
        ->and($school->primaryDomain()->first()->domain)->toBe('goldenstar.platform.test')
        ->and(inPlatform(fn () => SchoolProfile::where('school_id', $school->id)->value('district')))->toBe('Kumasi')
        ->and(Role::where('school_id', $school->id)->count())->toBe(count(SchoolRole::cases()))
        ->and(inPlatform(fn () => PlatformAuditLog::where('action', 'platform.school.created')->where('school_id', $school->id)->where('user_id', $this->super->id)->count()))->toBe(1);
});

it('makes a newly created school resolvable as a tenant', function () {
    $this->actingAs($this->super)->post("{$this->host}/schools", $this->payload);

    $this->get('http://goldenstar.platform.test/')->assertOk();
});

it('rejects duplicate codes, subdomains and reserved names', function (array $override, string $field) {
    $this->actingAs($this->super)->post("{$this->host}/schools", $this->payload);

    $this->actingAs($this->super)->post("{$this->host}/schools", array_merge($this->payload, ['name' => 'Another School'], $override))->assertSessionHasErrors($field);
})->with([
    'duplicate code' => [['slug' => 'another'], 'code'],
    'duplicate slug' => [['code' => 'NEW-1'], 'slug'],
    'reserved slug' => [['code' => 'NEW-2', 'slug' => 'admin'], 'slug'],
    'bad slug' => [['code' => 'NEW-3', 'slug' => 'bad slug!'], 'slug'],
    'bad email' => [['code' => 'NEW-4', 'slug' => 'fine', 'email' => 'nope'], 'email'],
    'bad type' => [['code' => 'NEW-5', 'slug' => 'fine', 'type' => 'galaxy'], 'type'],
]);

it('rejects a subdomain whose domain is already registered', function () {
    inPlatform(fn () => SchoolDomain::factory()->for($this->fixture['bright'])->create(['domain' => 'taken.platform.test']));

    $this->actingAs($this->super)->post("{$this->host}/schools", array_merge($this->payload, ['slug' => 'taken']))->assertSessionHasErrors('slug');
});

it('shows school details and hides private information without the view_details permission', function () {
    $member = User::factory()->create(['name' => 'Ama Owusu', 'email' => 'ama@brightfuture.test']);
    joinSchool($member, $this->fixture['bright'], SchoolRole::Teacher);
    $url = "{$this->host}/schools/{$this->fixture['bright']->public_id}";

    $this->actingAs($this->super)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('platform/schools/show')
        ->where('school.name', 'Bright Future Academy')
        ->where('details.memberships.total', 1)
        ->where('details.memberships.members.0.email', 'ama@brightfuture.test')
        ->where('details.memberships.members.0.roles', ['Teacher'])
        ->where('subscription.available', false));

    $sales = makePlatformUser(PlatformRole::SalesAdministrator);
    $this->actingAs($sales)->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('school.name', 'Bright Future Academy')->where('details', null));
});

it('audits every view of private school information', function () {
    $this->actingAs($this->super)->get("{$this->host}/schools/{$this->fixture['bright']->public_id}");
    $this->actingAs(makePlatformUser(PlatformRole::SalesAdministrator))->get("{$this->host}/schools/{$this->fixture['bright']->public_id}");

    $logs = inPlatform(fn () => PlatformAuditLog::where('action', 'platform.school.details_viewed')->get());

    expect($logs)->toHaveCount(1)
        ->and($logs->first()->user_id)->toBe($this->super->id)
        ->and($logs->first()->school_id)->toBe($this->fixture['bright']->id);
});

it('never shows one school\'s members on another school\'s page', function () {
    $royalMember = User::factory()->create(['email' => 'royal.only@example.test']);
    joinSchool($royalMember, $this->fixture['royal'], SchoolRole::Teacher);

    $this->actingAs($this->super)->get("{$this->host}/schools/{$this->fixture['bright']->public_id}")
        ->assertInertia(fn (Assert $page) => $page->where('details.memberships.total', 0)->where('details.memberships.members', []));
});

it('returns 404 for a school that does not exist', function () {
    $this->actingAs($this->super)->get("{$this->host}/schools/01HZZZZZZZZZZZZZZZZZZZZZZZ")->assertNotFound();
});

it('updates contact details with the update permission and records the changed fields only', function () {
    $this->actingAs($this->super)->patch("{$this->host}/schools/{$this->fixture['bright']->public_id}", [
        'name' => 'Bright Future Academy', 'type' => 'private', 'email' => 'new@brightfuture.test', 'phone' => '+233200000000', 'country' => 'GH', 'region' => 'Accra', 'district' => 'Tema',
    ])->assertRedirect();

    $log = inPlatform(fn () => PlatformAuditLog::where('action', 'platform.school.updated')->firstOrFail());

    expect($this->fixture['bright']->fresh()->email)->toBe('new@brightfuture.test')
        ->and($log->metadata['fields'])->toContain('email', 'phone', 'region', 'district')
        ->and(json_encode($log->metadata))->not->toContain('new@brightfuture.test');

    $this->actingAs(makePlatformUser(PlatformRole::SupportAdministrator))->patch("{$this->host}/schools/{$this->fixture['bright']->public_id}", ['name' => 'X'])->assertForbidden();
});

it('suspends a school only with a reason and records who, what and why', function () {
    $url = "{$this->host}/schools/{$this->fixture['bright']->public_id}/suspend";

    $this->actingAs($this->super)->post($url, [])->assertSessionHasErrors('reason');
    $this->actingAs($this->super)->post($url, ['reason' => 'abc'])->assertSessionHasErrors('reason');
    expect($this->fixture['bright']->fresh()->status)->toBe(SchoolStatus::Active);

    $this->actingAs($this->super)->post($url, ['reason' => 'Unpaid invoices after final notice'])->assertRedirect();

    $school = $this->fixture['bright']->fresh();
    $log = inPlatform(fn () => PlatformAuditLog::where('action', 'platform.school.suspended')->firstOrFail());

    expect($school->status)->toBe(SchoolStatus::Suspended)
        ->and($school->suspended_at)->not->toBeNull()
        ->and($log->user_id)->toBe($this->super->id)
        ->and($log->school_id)->toBe($school->id)
        ->and($log->metadata['previous_status'])->toBe('active')
        ->and($log->metadata['new_status'])->toBe('suspended')
        ->and($log->metadata['reason'])->toBe('Unpaid invoices after final notice')
        ->and($log->created_at)->not->toBeNull();
});

it('stops a suspended school from resolving as a tenant without deleting its data', function () {
    $member = User::factory()->create();
    joinSchool($member, $this->fixture['bright'], SchoolRole::Headteacher);

    $this->actingAs($this->super)->post("{$this->host}/schools/{$this->fixture['bright']->public_id}/suspend", ['reason' => 'Policy breach confirmed']);

    $this->actingAs($member)->get('http://brightfuture.platform.test/school')->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page->component('errors/school-unavailable')->where('reason', 'suspended'));
    expect(inPlatform(fn () => SchoolMembership::forSchool($this->fixture['bright'])->count()))->toBe(1)
        ->and(inPlatform(fn () => AcademicYear::forSchool($this->fixture['bright'])->count()))->toBe(1);
});

it('reactivates a suspended school and audits it', function () {
    $url = "{$this->host}/schools/{$this->fixture['bright']->public_id}";
    $this->actingAs($this->super)->post("{$url}/suspend", ['reason' => 'Temporary hold']);
    $this->actingAs($this->super)->post("{$url}/reactivate")->assertRedirect();

    $log = inPlatform(fn () => PlatformAuditLog::where('action', 'platform.school.reactivated')->firstOrFail());

    expect($this->fixture['bright']->fresh()->status)->toBe(SchoolStatus::Active)
        ->and($log->metadata['previous_status'])->toBe('suspended')
        ->and($log->metadata['new_status'])->toBe('active');
    $this->get('http://brightfuture.platform.test/')->assertOk();
});

it('activates a school that is still being set up', function () {
    $this->actingAs($this->super)->post("{$this->host}/schools", $this->payload);
    $school = inPlatform(fn () => School::where('code', 'GSS-001')->firstOrFail());

    $this->actingAs($this->super)->post("{$this->host}/schools/{$school->public_id}/activate")->assertRedirect();

    expect($school->fresh()->status)->toBe(SchoolStatus::Active)->and($school->fresh()->activated_at)->not->toBeNull();
});

it('refuses impossible status changes', function () {
    $url = "{$this->host}/schools/{$this->fixture['bright']->public_id}";

    $this->actingAs($this->super)->post("{$url}/reactivate")->assertSessionHasErrors('status');
    $this->actingAs($this->super)->post("{$url}/activate")->assertSessionHasErrors('status');
});

it('only lets roles with the specific permission suspend or reactivate', function () {
    $saas = makePlatformUser(PlatformRole::SaasAdministrator);
    $support = makePlatformUser(PlatformRole::SupportAdministrator);
    $url = "{$this->host}/schools/{$this->fixture['bright']->public_id}";

    $this->actingAs($support)->post("{$url}/suspend", ['reason' => 'Not allowed to do this'])->assertForbidden();
    $this->actingAs($saas)->post("{$url}/suspend", ['reason' => 'Allowed by SaaS administrator'])->assertRedirect();
    $this->actingAs($support)->post("{$url}/reactivate")->assertForbidden();
});

it('does not trust a school id supplied in the request body', function () {
    $this->actingAs($this->super)->post("{$this->host}/schools/{$this->fixture['bright']->public_id}/suspend", [
        'reason' => 'Valid reason here', 'school_id' => $this->fixture['royal']->id, 'school' => $this->fixture['royal']->public_id,
    ]);

    expect($this->fixture['bright']->fresh()->status)->toBe(SchoolStatus::Suspended)
        ->and($this->fixture['royal']->fresh()->status)->toBe(SchoolStatus::Active);
});

it('shows the dashboard with real school counts and pending sections instead of invented figures', function () {
    inPlatform(fn () => School::factory()->suspended()->create());

    $this->actingAs($this->super)->get($this->host)->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('platform/dashboard')
        ->where('schools.total', 3)->where('schools.active', 2)->where('schools.suspended', 1)->where('schools.onboarding', 0)
        // Phase 14: the revenue and student placeholders are replaced by real figures: no running subscription and no
        // enrolled student here, so nothing is counted (unpriced subscriptions would be counted, never estimated).
        ->missing('pending')->where('revenue', ['currencies' => [], 'counted' => 0, 'unpriced' => 0])
        // Payments are real since Phase 7: recorded payments only, none exist here.
        ->where('payments.collected', [])->where('payments.failed7d', 0)->where('payments.review', 0)
        ->where('students.active', 0)->where('students.schools', 0)
        // Phase 13: SMS is implemented, so the dashboard shows recorded SMS figures (none here) instead of a pending
        // section; still no invented numbers.
        ->missing('pending.sms')->where('sms.messages30d', 0)->where('sms.credits30d', 0)->where('sms.walletCredits', 0)->where('sms.provider', false)
        ->missing('mrr'));
});
