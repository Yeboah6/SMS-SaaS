<?php

use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Models\Audit\PlatformAuditLog;
use App\Models\User;
use App\Services\Authorization\RoleManagementService;
use App\Services\Examinations\ResultPublicationService;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 14.1 authorization boundaries of reports, exports and the activity logs, role by role (the effective
| permission matrix in docs/17-reports-analytics-audit/permissions.md), plus custom roles, the teacher scope, the
| separate platform.analytics.export permission, platform/school separation and tenant-role isolation.
*/

const P141_PLATFORM = 'http://admin.platform.test/platform';

/** School endpoints, each standing for one area of the matrix. */
const P141_SCHOOL_ENDPOINTS = [
    'students' => '/reports/students-population',
    'academics' => '/reports/academics-exam-summary',
    'attendance' => '/reports/attendance-by-class',
    'staffAttendance' => '/reports/attendance-staff',
    'staff' => '/reports/staff-population',
    'staffActivity' => '/reports/staff-activity',
    'communication' => '/reports/communication-announcements',
    'sms' => '/reports/sms-wallet',
    'workspaceExport' => '/reports/students-population/export?format=csv',
    'finance' => '/finance/reports/fee-categories',
    'financeExport' => '/finance/reports/fee-categories/export?format=csv',
    'inventory' => '/inventory/reports/out-of-stock',
    'inventoryExport' => '/inventory/reports/out-of-stock/export?format=csv',
    'audit' => '/audit',
    'auditExport' => '/audit/export?format=csv',
];

const P141_PLATFORM_ENDPOINTS = [
    'analytics' => '/analytics',
    'growth' => '/analytics/schools-growth',
    'revenue' => '/analytics/revenue-mrr',
    'smsUsage' => '/analytics/usage-sms',
    'growthExport' => '/analytics/schools-growth/export?format=csv',
    'revenueExport' => '/analytics/revenue-mrr/export?format=csv',
    'activity' => '/activity',
    'activityExport' => '/activity/export?format=csv',
];

beforeEach(function () {
    // Both schools are on a paid Starter subscription (financeSchools), so MRR and revenue reports have data.
    $this->f = financeSchools();
    $this->bright = $this->f['bright'];
    $this->royal = $this->f['royal'];
    $this->owner = $this->f['owner'];
});

/**
 * Status of every endpoint for one user, keyed like the endpoint list.
 *
 * @param  array<string, string>  $endpoints
 * @return array<string, int>
 */
function p141Statuses($test, User $user, string $base, array $endpoints): array
{
    $statuses = [];

    foreach ($endpoints as $key => $path) {
        $statuses[$key] = $test->actingAs($user)->get($base.$path)->getStatusCode();
    }

    return $statuses;
}

/** Expected statuses: the listed keys are allowed (200), every other endpoint is refused (403). */
function p141Allowed(array $endpoints, array $allowed): array
{
    return collect($endpoints)->map(fn ($path, string $key) => in_array($key, $allowed, true) ? 200 : 403)->all();
}

/** A member of Bright Future holding only a custom role with these permissions. */
function p141CustomRole($test, string $name, array $permissions): User
{
    inSchool($test->bright, fn () => app(RoleManagementService::class)->create($test->owner, $name, $permissions));
    $user = User::factory()->create();
    joinSchool($user, $test->bright, $name);

    return $user;
}

it('gives each school role exactly the report, export and activity-log access of the permission matrix', function () {
    $all = array_keys(P141_SCHOOL_ENDPOINTS);
    $matrix = [
        [SchoolRole::Proprietor, $all],
        [SchoolRole::SchoolAdministrator, ['students', 'academics', 'attendance', 'staffAttendance', 'staff', 'staffActivity', 'communication', 'sms', 'workspaceExport', 'audit']],
        [SchoolRole::AssistantHeadteacher, ['students', 'academics', 'attendance', 'staffAttendance', 'staff']],
        [SchoolRole::Accountant, ['finance', 'financeExport', 'inventory', 'inventoryExport']],
        [SchoolRole::Bursar, ['finance']],
        [SchoolRole::InventoryOfficer, ['inventory']],
        [SchoolRole::ExaminationOfficer, ['academics']],
        [SchoolRole::AdmissionsOfficer, ['students']],
    ];

    foreach ($matrix as [$role, $allowed]) {
        expect(p141Statuses($this, schoolManager($this->bright, $role), BRIGHT_SCHOOL, P141_SCHOOL_ENDPOINTS))
            ->toBe(p141Allowed(P141_SCHOOL_ENDPOINTS, $allowed), "Role {$role->value}");
    }

    // Teachers hold no report or activity-log permission at all.
    $teacher = teacherAccount($this->bright, makeTeacher($this->bright, $this->owner));
    expect(p141Statuses($this, $teacher, BRIGHT_SCHOOL, P141_SCHOOL_ENDPOINTS))->toBe(p141Allowed(P141_SCHOOL_ENDPOINTS, []));
});

it('gives each platform role exactly the analytics, export and activity-log access of the permission matrix', function () {
    $matrix = [
        [PlatformRole::SuperAdmin, array_keys(P141_PLATFORM_ENDPOINTS)],
        [PlatformRole::SaasAdministrator, ['analytics', 'growth', 'revenue', 'smsUsage', 'activity']],
        [PlatformRole::BillingAdministrator, ['analytics', 'growth', 'revenue', 'smsUsage', 'growthExport', 'revenueExport']],
        [PlatformRole::SalesAdministrator, ['analytics', 'growth']],
        [PlatformRole::SupportAdministrator, []],
    ];

    foreach ($matrix as [$role, $allowed]) {
        expect(p141Statuses($this, makePlatformUser($role), P141_PLATFORM, P141_PLATFORM_ENDPOINTS))
            ->toBe(p141Allowed(P141_PLATFORM_ENDPOINTS, $allowed), "Role {$role->value}");
    }
});

it('refuses to export platform analytics to a user who may only view them', function () {
    $saas = makePlatformUser(PlatformRole::SaasAdministrator);
    $billing = makePlatformUser(PlatformRole::BillingAdministrator);

    // The SaaS administrator sees the revenue report, without export buttons, and every export is refused.
    $this->actingAs($saas)->get(P141_PLATFORM.'/analytics/revenue-mrr')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('result.rows.0.plan', 'Starter')->where('exportFormats', []));

    foreach (['csv', 'xlsx', 'pdf'] as $format) {
        $this->actingAs($saas)->get(P141_PLATFORM."/analytics/revenue-mrr/export?format={$format}")->assertForbidden();
        $this->actingAs($saas)->get(P141_PLATFORM."/analytics/schools-growth/export?format={$format}")->assertForbidden();
    }

    expect(inPlatform(fn () => PlatformAuditLog::query()->where('action', 'platform.analytics.exported')->count()))->toBe(0);

    // Holding platform.analytics.export is not enough on its own: the report's own view permission still applies.
    $this->actingAs($billing)->get(P141_PLATFORM.'/analytics/revenue-mrr')->assertInertia(fn (Assert $page) => $page->where('exportFormats', ['csv', 'xlsx', 'pdf']));
    $this->actingAs($billing)->get(P141_PLATFORM.'/analytics/revenue-mrr/export?format=csv')->assertOk()->assertDownload();
    $sales = makePlatformUser(PlatformRole::SalesAdministrator);
    inPlatform(fn () => $sales->givePermissionTo('platform.analytics.export'));
    $sales = $sales->fresh();
    $this->actingAs($sales)->get(P141_PLATFORM.'/analytics/schools-growth/export?format=csv')->assertOk();
    $this->actingAs($sales)->get(P141_PLATFORM.'/analytics/revenue-mrr/export?format=csv')->assertForbidden();

    expect(inPlatform(fn () => PlatformAuditLog::query()->where('action', 'platform.analytics.exported')->orderBy('id')->pluck('user_id')->all()))
        ->toBe([$billing->id, $sales->id])
        // The platform activity log keeps its own export permission.
        ->and($this->actingAs($billing)->get(P141_PLATFORM.'/activity/export?format=csv')->getStatusCode())->toBe(403);
});

it('checks each report permission on its own in custom roles, and never widens one to another', function () {
    $comms = p141CustomRole($this, 'Communication reviewer', ['reports.view', 'reports.communication.view']);
    expect(p141Statuses($this, $comms, BRIGHT_SCHOOL, [
        'announcements' => '/reports/communication-announcements', 'deliveries' => '/reports/communication-deliveries',
        'sms' => '/reports/sms-wallet', 'storage' => '/reports/storage', 'export' => '/reports/communication-announcements/export?format=csv',
    ]))->toBe(['announcements' => 200, 'deliveries' => 403, 'sms' => 403, 'storage' => 403, 'export' => 403]);

    $staff = p141CustomRole($this, 'Staff reviewer', ['reports.view', 'reports.staff.view', 'reports.export']);
    expect(p141Statuses($this, $staff, BRIGHT_SCHOOL, [
        'population' => '/reports/staff-population', 'activity' => '/reports/staff-activity', 'attendance' => '/reports/staff-attendance',
        'export' => '/reports/staff-population/export?format=csv', 'students' => '/reports/students-population/export?format=csv', 'audit' => '/audit',
    ]))->toBe(['population' => 200, 'activity' => 403, 'attendance' => 403, 'export' => 200, 'students' => 403, 'audit' => 403]);

    // Academic reports also need permission to see results; the report permission alone opens none.
    $results = p141CustomRole($this, 'Results analyst', ['reports.view', 'reports.academics.view']);
    $this->actingAs($results)->get(BRIGHT_SCHOOL.'/reports/academics-exam-summary')->assertForbidden();

    // reports.export without the report's view permission exports nothing; finance and inventory keep their own gates.
    $exporter = p141CustomRole($this, 'Exporter only', ['reports.view', 'reports.export']);
    expect(p141Statuses($this, $exporter, BRIGHT_SCHOOL, [
        'students' => '/reports/students-population/export?format=csv', 'finance' => '/finance/reports/fee-categories/export?format=csv',
        'inventory' => '/inventory/reports/out-of-stock/export?format=csv', 'audit' => '/audit/export?format=csv',
    ]))->toBe(['students' => 403, 'finance' => 403, 'inventory' => 403, 'audit' => 403]);
});

it('limits academic reports of a teacher with a custom role to the classes they teach', function () {
    $exam = markedExamination($this->bright, $this->owner, $this->f['basic1'], $this->f['brightTerms'], [[$this->f['ama'], 36, 90], [$this->f['kofi'], 20, 45]]);
    inSchool($this->bright, fn () => app(ResultPublicationService::class)->publish($this->owner, $exam));
    $staff = makeTeacher($this->bright, $this->owner, 'Efua', 'Mensah');
    $teacher = p141CustomRole($this, 'Results reviewer', ['reports.view', 'reports.academics.view', 'results.view']);
    inSchool($this->bright, function () use ($staff, $teacher) {
        $staff->forceFill(['user_id' => $teacher->id])->save();
        $this->f['basic2']->forceFill(['class_teacher_id' => $staff->id])->save();
    });
    $url = BRIGHT_SCHOOL."/reports/academics-top-students?examination={$exam->public_id}";

    $this->actingAs($this->owner)->get($url)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('result.rows', fn ($rows) => collect($rows)->pluck('name')->all() === ['Ama Mensah', 'Kofi Asante']));
    // Basic 1's examination shows the teacher of Basic 2 nobody, and asking for Basic 1 by id is refused.
    $this->actingAs($teacher)->get($url)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('result.rows', [])->where('result.scope.0', 'Only the classes and streams you teach'));
    $this->actingAs($teacher)->get($url."&class={$this->f['basic1']->id}")->assertSessionHasErrors(['class' => 'Choose one of the classes you teach.']);
    $this->actingAs($teacher)->get(BRIGHT_SCHOOL."/reports/academics-top-students/export?format=csv&examination={$exam->public_id}")->assertForbidden();
});

it('keeps a person\'s roles to the school that gave them, and platform and school access apart', function () {
    // Proprietor of Royal Academy, plain teacher at Bright Future.
    $person = schoolManager($this->royal, SchoolRole::Proprietor);
    joinSchool($person, $this->bright, SchoolRole::Teacher->value);
    $brightPaths = ['/reports' => 403, '/reports/students-population' => 403, '/reports/students-population/export?format=csv' => 403,
        '/finance/reports/fee-categories' => 403, '/inventory/reports/out-of-stock' => 403, '/audit' => 403, '/audit/export?format=csv' => 403];

    foreach ($brightPaths as $path => $status) {
        expect($this->actingAs($person)->get(BRIGHT_SCHOOL.$path)->getStatusCode())->toBe($status, "Bright {$path}");
        expect($this->actingAs($person)->get(ROYAL_SCHOOL.$path)->getStatusCode())->toBe(200, "Royal {$path}");
    }

    // A school's proprietor has no platform access; the platform's Super Admin is no member of a school.
    $this->actingAs($this->owner)->get(P141_PLATFORM.'/analytics')->assertForbidden();
    $this->actingAs($this->owner)->get(P141_PLATFORM.'/activity/export?format=csv')->assertForbidden();
    $super = makePlatformUser(PlatformRole::SuperAdmin);
    $this->actingAs($super)->get(BRIGHT_SCHOOL.'/reports')->assertForbidden();
    $this->actingAs($super)->get(BRIGHT_SCHOOL.'/audit/export?format=csv')->assertForbidden();
    $this->actingAs($super)->get(BRIGHT_SCHOOL.'/finance/reports/fee-categories/export?format=csv')->assertForbidden();
});
