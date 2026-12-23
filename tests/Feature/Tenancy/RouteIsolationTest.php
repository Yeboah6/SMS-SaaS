<?php

use App\Enums\SchoolRole;
use App\Models\Academic\AcademicYear;
use App\Models\User;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->user = makePlatformUser();
    joinSchool($this->user, $this->fixture['bright'], SchoolRole::Headteacher);
    joinSchool($this->user, $this->fixture['royal'], SchoolRole::Headteacher);

    Route::middleware(['web', 'tenant.school'])->get('/__tenancy/years/{academicYear}', fn (AcademicYear $academicYear) => response()->json(['name' => $academicYear->name, 'school_id' => $academicYear->school_id]));
    Route::middleware(['web', 'tenant.school'])->get('/__tenancy/years', fn () => response()->json(AcademicYear::pluck('id')));
});

it('requires a school context for school routes', function () {
    $this->actingAs($this->user)->get('http://admin.platform.test/school')->assertNotFound();
    $this->actingAs($this->user)->get('http://localhost/portal')->assertNotFound();
});

it('serves school routes on a valid school domain', function () {
    $this->actingAs($this->user)->get('http://brightfuture.platform.test/school')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/dashboard')->where('tenant.context', 'school')->where('tenant.school.slug', 'brightfuture'));
});

it('keeps platform routes off school domains', function () {
    $this->actingAs($this->user)->get('http://brightfuture.platform.test/platform')->assertNotFound();
    $this->actingAs($this->user)->get('http://admin.platform.test/platform')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('platform/dashboard')->where('tenant.context', 'platform')->where('tenant.school', null));
});

it('rejects unknown school domains on every route', function () {
    foreach (['/school', '/portal', '/platform', '/', '/login'] as $path) {
        $this->actingAs($this->user)->get("http://ghost.platform.test{$path}")->assertNotFound();
    }
});

it('rejects domains that merely contain the platform domain', function () {
    $this->get('http://platform.test.evil.com/')->assertNotFound();
    $this->get('http://brightfuture.platform.test.evil.com/school')->assertNotFound();
});

it('keeps the health endpoint available on any host', function () {
    $this->getJson('http://203.0.113.10/health')->assertOk();
});

it('returns 404 for another school\'s record id on a direct URL (route model binding)', function () {
    $own = $this->fixture['brightYear'];
    $other = $this->fixture['royalYear'];

    $this->getJson("http://brightfuture.platform.test/__tenancy/years/{$own->id}")->assertOk()->assertJson(['name' => '2025/2026', 'school_id' => $this->fixture['bright']->id]);
    $this->getJson("http://brightfuture.platform.test/__tenancy/years/{$other->id}")->assertNotFound();
    $this->getJson("http://royalacademy.platform.test/__tenancy/years/{$other->id}")->assertOk();
});

it('lists only the current school\'s records', function () {
    $this->getJson('http://brightfuture.platform.test/__tenancy/years')->assertExactJson([$this->fixture['brightYear']->id]);
    $this->getJson('http://royalacademy.platform.test/__tenancy/years')->assertExactJson([$this->fixture['royalYear']->id]);
});

it('does not trust forwarded host headers', function () {
    $this->actingAs($this->user)
        ->withHeaders(['X-Forwarded-Host' => 'royalacademy.platform.test'])
        ->get('http://brightfuture.platform.test/school')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('tenant.school.slug', 'brightfuture'));
});

it('shows each request the tenant of its own host (no shared state between domains)', function () {
    $bright = $this->actingAs($this->user)->get('http://brightfuture.platform.test/school');
    $royal = $this->actingAs($this->user)->get('http://royalacademy.platform.test/school');

    $bright->assertInertia(fn (Assert $page) => $page->where('tenant.school.name', 'Bright Future Academy'));
    $royal->assertInertia(fn (Assert $page) => $page->where('tenant.school.name', 'Royal Academy')->missing('tenant.school.id'));
});

it('shows a clear page for suspended and deactivated schools', function () {
    $this->fixture['bright']->update(['status' => 'suspended']);
    $this->get('http://brightfuture.platform.test/')->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page->component('errors/school-unavailable')->where('reason', 'suspended')->where('schoolName', 'Bright Future Academy'));

    $this->fixture['royal']->update(['status' => 'deactivated']);
    $this->get('http://royalacademy.platform.test/')->assertStatus(410)
        ->assertInertia(fn (Assert $page) => $page->component('errors/school-unavailable')->where('reason', 'deactivated'));
});

it('lets a pending-setup school be reached', function () {
    $this->fixture['bright']->update(['status' => 'onboarding']);

    $this->get('http://brightfuture.platform.test/')->assertOk();
});
