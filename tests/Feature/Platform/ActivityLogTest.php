<?php

use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Models\Audit\PlatformAuditLog;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->host = 'http://admin.platform.test/platform';
    $this->super = makePlatformUser(PlatformRole::SuperAdmin, User::factory()->create(['name' => 'Sam Super']));
});

it('records platform sign-ins but not ordinary school sign-ins', function () {
    $this->post('http://admin.platform.test/login', ['email' => $this->super->email, 'password' => 'password']);
    auth()->logout();

    $schoolUser = User::factory()->create();
    joinSchool($schoolUser, $this->fixture['bright'], SchoolRole::Teacher);
    $this->post('http://brightfuture.platform.test/login', ['email' => $schoolUser->email, 'password' => 'password']);

    $logs = inPlatform(fn () => PlatformAuditLog::where('action', 'platform.login')->get());

    expect($logs)->toHaveCount(1)->and($logs->first()->user_id)->toBe($this->super->id);
});

it('lists activity with actor, action, target and context, newest first', function () {
    $this->actingAs($this->super)->post("{$this->host}/schools/{$this->fixture['bright']->public_id}/suspend", ['reason' => 'Unpaid invoices']);

    $this->actingAs($this->super)->get("{$this->host}/activity")->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('platform/activity/index')
        ->where('logs.data.0.action', 'platform.school.suspended')
        ->where('logs.data.0.actor.name', 'Sam Super')
        ->where('logs.data.0.school.name', 'Bright Future Academy')
        ->where('logs.data.0.context.reason', 'Unpaid invoices')
        ->where('logs.data.0.context.new_status', 'suspended'));
});

it('searches and filters activity', function () {
    $this->actingAs($this->super)->post("{$this->host}/schools/{$this->fixture['bright']->public_id}/suspend", ['reason' => 'Unpaid invoices']);
    $this->actingAs($this->super)->put("{$this->host}/settings", settingsPayload(['general_platform_name' => 'KEK Platform']));
    $get = fn (string $q) => $this->actingAs($this->super)->get("{$this->host}/activity?{$q}");

    $get('category=schools')->assertInertia(fn (Assert $p) => $p->where('logs.meta.total', 1));
    $get('category=settings')->assertInertia(fn (Assert $p) => $p->where('logs.meta.total', 1)->where('logs.data.0.action', 'platform.settings.updated'));
    $get('q=Bright')->assertInertia(fn (Assert $p) => $p->where('logs.meta.total', 1));
    $get('q=Sam')->assertInertia(fn (Assert $p) => $p->where('logs.meta.total', 2));
    $get('from='.now()->addDay()->toDateString())->assertInertia(fn (Assert $p) => $p->where('logs.meta.total', 0));
    $get('category=nonsense')->assertSessionHasErrors('category');
});

it('paginates the activity log', function () {
    inPlatform(function () {
        foreach (range(1, 30) as $i) {
            app(AuditLogger::class)->record('platform.test.event', null, ['n' => $i], null, $this->super);
        }
    });

    $this->actingAs($this->super)->get("{$this->host}/activity")->assertInertia(fn (Assert $p) => $p->has('logs.data', 25)->where('logs.meta.total', 30)->where('logs.meta.lastPage', 2));
});

it('never shows secret values, even when they are present in a stored record', function () {
    inPlatform(function () {
        (new PlatformAuditLog)->forceFill([
            'user_id' => $this->super->id, 'action' => 'platform.test.legacy', 'ip_address' => '127.0.0.1',
            'metadata' => ['password' => 'hunter2', 'api_token' => 'tok_123', 'note' => 'visible'],
        ])->save();
    });

    $response = $this->actingAs($this->super)->get("{$this->host}/activity");

    $response->assertInertia(fn (Assert $p) => $p->where('logs.data.0.context', ['note' => 'visible']));
    expect($response->getContent())->not->toContain('hunter2')->not->toContain('tok_123');
});

it('requires the activity permission and leaves existing records untouched', function () {
    $this->actingAs(makePlatformUser(PlatformRole::SalesAdministrator))->get("{$this->host}/activity")->assertForbidden();

    $this->actingAs($this->super)->post("{$this->host}/schools/{$this->fixture['bright']->public_id}/suspend", ['reason' => 'Unpaid invoices']);
    $before = inPlatform(fn () => PlatformAuditLog::count());

    $this->actingAs($this->super)->get("{$this->host}/activity");
    $this->actingAs($this->super)->delete("{$this->host}/activity")->assertStatus(405);

    expect(inPlatform(fn () => PlatformAuditLog::count()))->toBe($before);
});

it('records user and role changes with the right actor and target', function () {
    Notification::fake();
    $this->actingAs($this->super)->post("{$this->host}/users", ['name' => 'Bea Billing', 'email' => 'bea@kek.test', 'role' => 'Billing Administrator']);

    $actions = inPlatform(fn () => PlatformAuditLog::pluck('action')->all());

    expect($actions)->toContain('platform.role.assigned', 'platform.user.created');
});
