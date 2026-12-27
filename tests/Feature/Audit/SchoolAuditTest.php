<?php

use App\Enums\SchoolRole;
use App\Models\Audit\PlatformAuditLog;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Authorization\RoleManagementService;
use App\Support\Spreadsheet\SpreadsheetReader;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 14 school activity log: the existing school_audit_logs table, read-only, of the current school only, with
| finance, inventory and subscription entries limited to holders of those permissions, secrets and message contents
| left out, the browser and address of each action, sign-ins, and an audited, size-limited export.
*/

const P14_FIREFOX = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:120.0) Gecko/20100101 Firefox/120.0';

beforeEach(function () {
    $f = peopleSchools(50);
    $this->bright = $f['bright'];
    $this->royal = $f['royal'];
    $this->owner = schoolManager($this->bright, SchoolRole::Proprietor);
    $this->royalOwner = schoolManager($this->royal, SchoolRole::Proprietor);
});

function p14Audit(School $school, string $action, array $metadata, User $actor): void
{
    inSchool($school, fn () => app(AuditLogger::class)->record($action, null, $metadata, actor: $actor));
}

function p14AuditUser($test, string $role, array $permissions): User
{
    inSchool($test->bright, fn () => app(RoleManagementService::class)->create($test->owner, $role, $permissions));
    $user = User::factory()->create();
    joinSchool($user, $test->bright, $role);

    return $user;
}

it('shows the school its own activity only, to holders of audit.view', function () {
    p14Audit($this->bright, 'students.updated', ['field' => 'name'], $this->owner);
    p14Audit($this->royal, 'students.updated', ['field' => 'royal-only'], $this->royalOwner);
    $total = inSchool($this->bright, fn () => SchoolAuditLog::query()->count());

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/audit')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('school/audit/index')
        ->where('logs.meta.total', $total)
        ->where('logs.data.0.action', 'students.updated')
        ->where('logs.data.0.context.field', 'name')
        ->where('canExport', true)
        ->where('actors', fn ($actors) => collect($actors)->pluck('value')->doesntContain((string) $this->royalOwner->id)));

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/audit?q=royal-only')->assertInertia(fn (Assert $page) => $page->where('logs.meta.total', 0));

    // The school administrator reads the log but cannot export it; teachers and admissions officers cannot read it.
    $this->actingAs(schoolManager($this->bright, SchoolRole::SchoolAdministrator))->get(BRIGHT_SCHOOL.'/audit')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('canExport', false));
    $this->actingAs(schoolManager($this->bright, SchoolRole::AdmissionsOfficer))->get(BRIGHT_SCHOOL.'/audit')->assertForbidden();
    $this->actingAs(teacherAccount($this->bright, makeTeacher($this->bright, $this->owner)))->get(BRIGHT_SCHOOL.'/audit')->assertForbidden();
});

it('leaves finance, inventory and subscription entries out for users without those permissions', function () {
    p14Audit($this->bright, 'finance.payment.recorded', ['receipt' => 'RCT-1'], $this->owner);
    p14Audit($this->bright, 'inventory.stock.adjusted', ['item' => 'Exercise book'], $this->owner);
    p14Audit($this->bright, 'subscription.addon.requested', ['addon' => 'storage'], $this->owner);
    p14Audit($this->bright, 'students.updated', ['field' => 'name'], $this->owner);
    $auditor = p14AuditUser($this, 'Auditor', ['audit.view']);

    $this->actingAs($auditor)->get(BRIGHT_SCHOOL.'/audit')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->where('logs.data', fn ($logs) => collect($logs)->pluck('action')->filter(fn ($a) => preg_match('/^(finance|fees|inventory|subscription)\./', $a))->isEmpty())
        ->where('categories', fn ($c) => collect($c)->pluck('value')->intersect(['finance', 'inventory', 'subscription'])->isEmpty()));
    $this->actingAs($auditor)->get(BRIGHT_SCHOOL.'/audit?category=finance')->assertSessionHasErrors('category');

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/audit?category=finance')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('logs.meta.total', 1)->where('logs.data.0.action', 'finance.payment.recorded'));
});

it('never shows passwords, tokens, secrets or message contents', function () {
    p14Audit($this->bright, 'account.password_changed', [
        'password' => 'hunter2-secret', 'reset_token' => 'tok-123', 'api_secret' => 'sk_live_x', 'body' => 'Dear parents, the school closes early.',
        'reason' => 'Requested by the user',
    ], $this->owner);

    $response = $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/audit?q=password_changed')->assertOk();
    $context = $response->viewData('page')['props']['logs']['data'][0]['context'];

    expect($context)->toHaveKey('reason')->not->toHaveKeys(['password', 'reset_token', 'api_secret', 'body'])
        ->and(json_encode($response->viewData('page')['props']))->not->toContain('hunter2-secret')->not->toContain('tok-123')
        ->not->toContain('sk_live_x')->not->toContain('closes early');
});

it('records the browser, the address and school sign-ins', function () {
    $teacher = teacherAccount($this->bright, makeTeacher($this->bright, $this->owner));

    $this->withHeader('User-Agent', P14_FIREFOX)->post('http://brightfuture.platform.test/login', ['email' => $teacher->email, 'password' => 'password']);
    auth()->logout();

    $login = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'auth.login')->sole());
    expect($login->user_id)->toBe($teacher->id)->and($login->user_agent)->toBe(P14_FIREFOX)->and($login->ip_address)->not->toBeNull()
        // A sign-in at one school is not written to another school's log.
        ->and(inSchool($this->royal, fn () => SchoolAuditLog::query()->where('action', 'auth.login')->count()))->toBe(0);

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/audit?category=access')->assertInertia(fn (Assert $page) => $page
        ->where('logs.data.0.action', 'auth.login')->where('logs.data.0.client', 'Firefox on Windows')->where('logs.data.0.label', fn ($label) => $label !== ''));

    // Platform sign-ins keep going to the platform log only.
    auth()->logout();
    $super = makePlatformUser();
    $this->withHeader('User-Agent', P14_FIREFOX)->post('http://admin.platform.test/login', ['email' => $super->email, 'password' => 'password']);
    expect(inPlatform(fn () => PlatformAuditLog::query()->where('action', 'platform.login')->sole()->user_agent))->toBe(P14_FIREFOX);
});

it('cannot change or delete an entry', function () {
    p14Audit($this->bright, 'students.updated', ['field' => 'name'], $this->owner);
    $log = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'students.updated')->sole());

    expect(fn () => inSchool($this->bright, fn () => $log->forceFill(['action' => 'students.viewed'])->save()))->toThrow(LogicException::class)
        ->and(fn () => inSchool($this->bright, fn () => $log->delete()))->toThrow(LogicException::class)
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->whereKey($log->id)->value('action')))->toBe('students.updated');

    expect($this->actingAs($this->owner)->delete(BRIGHT_SCHOOL."/audit/{$log->id}")->status())->toBeIn([404, 405])
        ->and($this->actingAs($this->owner)->put(BRIGHT_SCHOOL."/audit/{$log->id}", ['action' => 'x'])->status())->toBeIn([404, 405]);
});

it('filters by person and date, and refuses a person from another school', function () {
    p14Audit($this->bright, 'students.updated', ['field' => 'name'], $this->owner);
    $tomorrow = now()->addDay()->toDateString();

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/audit?actor={$this->owner->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('logs.data', fn ($logs) => collect($logs)->pluck('actor.name')->unique()->values()->all() === [$this->owner->name]));
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/audit?from={$tomorrow}")->assertInertia(fn (Assert $page) => $page->where('logs.meta.total', 0));
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/audit?actor={$this->royalOwner->id}")->assertSessionHasErrors('actor');
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/audit?from=2027-02-01&to=2027-01-01')->assertSessionHasErrors('to');
});

it('exports the filtered log with audit.export, within the limit, and records the export', function () {
    p14Audit($this->bright, 'students.updated', ['field' => 'name'], $this->owner);
    p14Audit($this->royal, 'students.updated', ['field' => 'royal-only'], $this->royalOwner);

    $response = $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/audit/export?format=csv&q=students.updated')->assertOk()->assertDownload();
    $rows = SpreadsheetReader::read($response->baseResponse->getFile()->getPathname(), 'csv', 1000);
    $flat = collect($rows)->map(fn ($r) => implode('|', $r))->implode("\n");
    expect($flat)->toContain('Bright Future Academy')->toContain('Date and time|Done by|Action|Category|Record|Details|IP address|Client')
        ->toContain('field: name')->not->toContain('royal-only');

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/audit/export?format=xlsx')->assertOk()->assertDownload();
    $this->actingAs(schoolManager($this->bright, SchoolRole::SchoolAdministrator))->get(BRIGHT_SCHOOL.'/audit/export?format=csv')->assertForbidden();

    config(['reports.export_max_rows' => 1]);
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/audit/export?format=csv')->assertSessionHasErrors('format');

    $exports = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'audit.exported')->get());
    expect($exports)->toHaveCount(2)->and($exports->first()->metadata)->toMatchArray(['format' => 'csv', 'filters' => ['q' => 'students.updated']]);
});
