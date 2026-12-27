<?php

use App\Enums\Finance\FeeRefundStatus;
use App\Enums\SchoolRole;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Finance\FeeRefund;
use App\Models\People\StaffMember;
use App\Models\User;
use App\Services\Attendance\StudentAttendanceService;
use App\Services\Authorization\RoleManagementService;
use App\Services\Examinations\ResultPublicationService;
use App\Services\Finance\FeePaymentService;
use App\Services\Finance\FinanceReports;
use App\Services\Reports\ReportCatalogue;
use App\Services\Reports\ReportScope;
use App\Support\Spreadsheet\SpreadsheetReader;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 14 school reporting workspace: the directory follows the user's permissions, every report runs on the
| current school's own records, filter ids from another school (or a class a teacher does not teach) are refused,
| figures match the records created here, and exports carry the same figures and are audited.
*/

beforeEach(function () {
    $this->f = financeSchools();
    $this->bright = $this->f['bright'];
    $this->royal = $this->f['royal'];
    $this->owner = $this->f['owner'];
    $this->terms = $this->f['brightTerms'];
});

/** Runs one report as a user, in their school, the way the controller does. */
function p14Report($test, User $user, string $key, array $filters = [], ?array $page = null): array
{
    return inSchool($test->bright, function () use ($user, $key, $filters, $page) {
        $catalogue = app(ReportCatalogue::class);

        return $catalogue->run($catalogue->find($key), ReportScope::for($user), $filters, $page);
    });
}

function p14Download($response, string $format = 'csv'): array
{
    return SpreadsheetReader::read($response->baseResponse->getFile()->getPathname(), $format, 1000);
}

/** A school member holding a custom role with exactly these permissions, linked to a staff record. */
function p14CustomRoleUser($test, string $name, array $permissions): array
{
    inSchool($test->bright, fn () => app(RoleManagementService::class)->create($test->owner, $name, $permissions));
    $staff = makeTeacher($test->bright, $test->owner, 'Efua', 'Mensah');
    $user = User::factory()->create(['name' => 'Efua Mensah']);
    joinSchool($user, $test->bright, $name);
    inSchool($test->bright, fn () => $staff->forceFill(['user_id' => $user->id])->save());

    return [$user, $staff];
}

function p14Registers($test): void
{
    $service = app(StudentAttendanceService::class);
    inSchool($test->bright, function () use ($service, $test) {
        $service->record($test->owner, $test->f['basic1'], $test->f['streamA'], '2027-01-14', [$test->f['ama']->id => ['status' => 'present']]);
        $service->record($test->owner, $test->f['basic1'], $test->f['streamB'], '2027-01-14', [$test->f['kofi']->id => ['status' => 'absent']]);
        $service->record($test->owner, $test->f['basic2'], null, '2027-01-13', [$test->f['yaw']->id => ['status' => 'absent']]);
        $service->record($test->owner, $test->f['basic2'], null, '2027-01-14', [$test->f['yaw']->id => ['status' => 'present']]);
    });
}

it('lists only the reports each role may open', function () {
    $keys = fn (User $user) => collect($this->actingAs($user)->get(BRIGHT_SCHOOL.'/reports')->assertOk()->viewData('page')['props']['categories'])
        ->flatMap(fn ($c) => collect($c['reports'])->pluck('href'))->all();

    $all = $keys($this->owner);
    expect($all)->toContain('/school/reports/students-population', '/school/reports/academics-grades', '/school/reports/attendance-by-class',
        '/school/reports/staff-accounts', '/school/reports/sms-wallet', '/school/reports/storage', '/school/finance/reports/fee-categories',
        '/school/inventory/reports/category-performance');

    $admissions = $keys(schoolManager($this->bright, SchoolRole::AdmissionsOfficer));
    expect($admissions)->toContain('/school/reports/students-population')
        ->not->toContain('/school/reports/attendance-by-class')
        ->not->toContain('/school/reports/academics-grades')
        ->not->toContain('/school/finance/reports/fee-categories')
        ->not->toContain('/school/reports/staff-accounts')
        ->not->toContain('/school/reports/sms-wallet');

    // The accountant reaches the finance reports, not the student, staff or SMS ones.
    $accountant = $keys(schoolManager($this->bright, SchoolRole::Accountant));
    expect($accountant)->toContain('/school/finance/reports/collection-trend')
        ->not->toContain('/school/reports/students-population')
        ->not->toContain('/school/reports/staff-accounts');

    // Teachers have no reports.view: neither the workspace nor a report opens.
    $teacher = teacherAccount($this->bright, makeTeacher($this->bright, $this->owner));
    $this->actingAs($teacher)->get(BRIGHT_SCHOOL.'/reports')->assertForbidden();
    $this->actingAs($teacher)->get(BRIGHT_SCHOOL.'/reports/students-population')->assertForbidden();
});

it('refuses a report the user may not open, and unknown reports', function () {
    $admissions = schoolManager($this->bright, SchoolRole::AdmissionsOfficer);

    $this->actingAs($admissions)->get(BRIGHT_SCHOOL.'/reports/students-population')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/reports/workspace')->where('report.key', 'students-population')
            ->where('exportFormats', []));
    $this->actingAs($admissions)->get(BRIGHT_SCHOOL.'/reports/attendance-by-class')->assertForbidden();
    $this->actingAs($admissions)->get(BRIGHT_SCHOOL.'/reports/students-population/export?format=csv')->assertForbidden();
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/reports/no-such-report')->assertNotFound();
});

it('opens every report of every category for the proprietor', function () {
    $reports = inSchool($this->bright, fn () => app(ReportCatalogue::class)->reports());

    foreach (array_keys($reports) as $key) {
        $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/reports/{$key}")->assertOk()
            ->assertInertia(fn (Assert $page) => $page->component('school/reports/workspace')->has('result.columns')->has('result.rows')->has('result.scope')
                ->where('exportFormats', ['csv', 'xlsx', 'pdf']));
    }
});

it('refuses filter ids that belong to another school', function () {
    $royalYear = $this->f['royalYear'];
    $royalExam = makeExamination($this->royal, $this->f['royalOwner'], $this->f['royalTerms'][2]);

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/reports/students-by-class?class={$this->f['royalClass']->id}")->assertSessionHasErrors('class');
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/reports/students-by-class?year={$royalYear->id}")->assertSessionHasErrors('year');
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/reports/academics-subjects?examination={$royalExam->public_id}")->assertSessionHasErrors('examination');
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL."/reports/attendance-by-period?term={$this->f['royalTerms'][2]->id}")->assertSessionHasErrors('term');
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/reports/staff-accounts?status=anything')->assertSessionHasErrors('status');
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/reports/students-admissions?from=2027-02-01&to=2027-01-01')->assertSessionHasErrors('to');
});

it('counts students of the current school only, by status and gender', function () {
    $result = p14Report($this, $this->owner, 'students-population');
    $active = collect($result['rows'])->firstWhere('status', 'Active');

    // Ama, Kofi and Yaw are Bright Future's; Esi is Royal Academy's and never counted here.
    expect($active['total'])->toBe(3)->and($result['totals']['total'])->toBe(3);

    $byClass = p14Report($this, $this->owner, 'students-by-class');
    expect(collect($byClass['rows'])->sum('total'))->toBe(3);
});

it('limits a teacher with a custom role to the classes they teach', function () {
    p14Registers($this);
    [$teacher, $staff] = p14CustomRoleUser($this, 'Register Reviewer', ['reports.view', 'reports.attendance.view', 'attendance.view']);
    inSchool($this->bright, fn () => $this->f['basic2']->forceFill(['class_teacher_id' => $staff->id])->save());

    $owner = p14Report($this, $this->owner, 'attendance-by-class', ['term' => $this->terms[2]->id]);
    expect(collect($owner['rows'])->pluck('class')->all())->toHaveCount(3);

    $this->actingAs($teacher)->get(BRIGHT_SCHOOL."/reports/attendance-by-class?term={$this->terms[2]->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('result.rows', fn ($rows) => collect($rows)->pluck('class')->all() === ['Basic 2'])
            ->where('result.scope.0', 'Only the classes and streams you teach'));

    // Another class by id is refused, not silently emptied.
    $this->actingAs($teacher)->get(BRIGHT_SCHOOL."/reports/attendance-by-student?class={$this->f['basic1']->id}")
        ->assertSessionHasErrors(['class' => 'Choose one of the classes you teach.']);
    $this->actingAs($teacher)->get(BRIGHT_SCHOOL."/reports/attendance-by-student?class={$this->f['basic2']->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('result.rows.0.name', 'Yaw Boateng')
            ->where('options.classes', fn ($classes) => collect($classes)->pluck('label')->all() === ['Basic 2']));

    // The custom role does not reach finance, staff or the activity log.
    $this->actingAs($teacher)->get(BRIGHT_SCHOOL.'/reports/staff-accounts')->assertForbidden();
    $this->actingAs($teacher)->get(BRIGHT_SCHOOL.'/finance/reports/fee-categories')->assertForbidden();
    $this->actingAs($teacher)->get(BRIGHT_SCHOOL.'/audit')->assertForbidden();
});

it('works out attendance rates from the registers taken', function () {
    p14Registers($this);

    $byClass = collect(p14Report($this, $this->owner, 'attendance-by-class', ['term' => $this->terms[2]->id])['rows']);
    $basic2 = $byClass->firstWhere('class', 'Basic 2');
    expect($basic2['registers'])->toBe(2)->and($basic2['total'])->toBe(2)->and($basic2['present'])->toBe(1)->and($basic2['absent'])->toBe(1)
        ->and((float) $basic2['rate'])->toBe(50.0);

    // Frequent absences: with at least 5 marks required, two days are not enough to list anybody.
    expect(p14Report($this, $this->owner, 'attendance-frequent-absence', ['term' => $this->terms[2]->id], ['page' => 1, 'perPage' => 50])['rows'])->toBe([]);
    config(['reports.frequent_absence.minimum_marks' => 1]);
    $absent = collect(p14Report($this, $this->owner, 'attendance-frequent-absence', ['term' => $this->terms[2]->id], ['page' => 1, 'perPage' => 50])['rows']);
    expect($absent->pluck('name')->sort()->values()->all())->toBe(['Kofi Asante', 'Yaw Boateng']);
});

it('follows the examination grading system and ranks only complete published results', function () {
    $exam = markedExamination($this->bright, $this->owner, $this->f['basic1'], $this->terms, [[$this->f['ama'], 36, 90], [$this->f['kofi'], 20, 45]]);

    // Nothing is reported before the results are published.
    expect(p14Report($this, $this->owner, 'academics-grades', ['examination' => $exam->public_id])['rows'])->toBe([]);
    inSchool($this->bright, fn () => app(ResultPublicationService::class)->publish($this->owner, $exam));

    $grades = collect(p14Report($this, $this->owner, 'academics-grades', ['examination' => $exam->public_id])['rows'])->keyBy('grade');
    // Ama: 36/40 × 40 + 90/100 × 60 = 90 (A1); Kofi: 20 + 27 = 47 (F9). Bands come from the school's grading system.
    expect($grades->keys()->all())->toBe(['A1', 'B2', 'C4', 'F9'])
        ->and($grades['A1']['results'])->toBe(1)->and($grades['F9']['results'])->toBe(1)->and($grades['B2']['results'])->toBe(0);

    $top = p14Report($this, $this->owner, 'academics-top-students', ['examination' => $exam->public_id]);
    expect(collect($top['rows'])->pluck('name')->all())->toBe(['Ama Mensah', 'Kofi Asante'])
        ->and(collect($top['rows'])->pluck('rank')->all())->toBe([1, 2]);

    $subjects = p14Report($this, $this->owner, 'academics-subjects', ['examination' => $exam->public_id]);
    expect($subjects['rows'][0])->toMatchArray(['results' => 2]);
});

it('keeps fee refunds awaiting the provider out of the money collected', function () {
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear']);
    billTerm($this->bright, $this->owner, $this->terms[2]);
    $cash = payFees($this->bright, $this->owner, $this->f['kofi'], '300.00');
    $online = onlineFeePayment($this->bright, $this->f['ama'], '500.00');
    $payments = app(FeePaymentService::class);
    inSchool($this->bright, fn () => $payments->refund($this->owner, $cash->fresh(), ['amount' => '100.00', 'school_payment_method_id' => paymentMethod($this->bright)->id, 'refunded_on' => '2027-01-15', 'reason' => 'Paid twice']));
    inSchool($this->bright, fn () => $payments->refund($this->owner, $online->fresh(), ['amount' => '200.00', 'channel' => 'provider', 'reason' => 'Charged twice by the bank']));

    $refunds = inSchool($this->bright, fn () => app(FinanceReports::class)->run('refunds', []));
    expect(collect($refunds['summary'])->pluck('value', 'label')->all())->toMatchArray([
        'Completed (deducted from collections)' => 'GHS 100.00', 'Awaiting the provider (not deducted)' => 'GHS 200.00',
    ]);

    $trend = inSchool($this->bright, fn () => app(FinanceReports::class)->run('collection-trend', ['from' => '2027-01-01', 'to' => '2027-01-31']));
    // 300 + 500 received, less only the completed 100.
    expect($trend['totals']['net'])->toBe('700.00');

    $methods = inSchool($this->bright, fn () => app(FinanceReports::class)->run('payment-methods', []));
    expect($methods['totals'])->toMatchArray(['received' => '800.00', 'refunded' => '100.00', 'net' => '700.00'])
        ->and(inSchool($this->bright, fn () => FeeRefund::query()->where('status', FeeRefundStatus::AwaitingProvider->value)->count()))->toBe(1);

    // School fees are never SaaS revenue: no platform payment row exists for them.
    expect(DB::table('payments')->where('school_id', $this->bright->id)->where('amount', '500.00')->exists())->toBeFalse();
});

it('shows included and purchased SMS credits separately, and storage without a quota as not configured', function () {
    smsIncluded($this->bright, 40);
    smsCredits($this->bright, 25);

    $wallet = p14Report($this, $this->owner, 'sms-wallet');
    expect(collect($wallet['summary'])->pluck('value', 'label')->all())->toMatchArray([
        'Balance' => '65', 'Included left (expires at term end)' => '40', 'Purchased left (never expires)' => '25',
    ]);
    // Royal Academy's wallet is not read.
    smsCredits($this->royal, 1000);
    expect(collect(p14Report($this, $this->owner, 'sms-wallet')['summary'])->firstWhere('label', 'Balance')['value'])->toBe('65');

    setStorage($this->bright, null);
    $storage = p14Report($this, $this->owner, 'storage');
    expect(collect($storage['summary'])->firstWhere('label', 'Storage')['value'])->toBe('Not configured')
        ->and(implode(' ', $storage['notes']))->toContain('never unlimited');
});

it('shows no contact details or message contents in staff and communication reports', function () {
    $staff = makeTeacher($this->bright, $this->owner, 'Yaa', 'Asantewaa');
    inSchool($this->bright, fn () => $staff->forceFill(['email' => 'yaa.private@example.test', 'phone' => '0244000111'])->save());

    $accounts = p14Report($this, $this->owner, 'staff-accounts', [], ['page' => 1, 'perPage' => 50]);
    $flat = json_encode($accounts);
    expect($flat)->toContain('Yaa Asantewaa')->not->toContain('yaa.private@example.test')->not->toContain('0244000111');

    $log = p14Report($this, $this->owner, 'communication-delivery-log', [], ['page' => 1, 'perPage' => 50]);
    expect(collect($log['columns'])->pluck('key')->all())->not->toContain('body')->not->toContain('message');
});

it('paginates long reports on screen and exports every row up to the limit', function () {
    config(['reports.per_page' => 2]);
    foreach (range(1, 3) as $n) {
        makeTeacher($this->bright, $this->owner, 'Staff', "Member {$n}");
    }

    $total = inSchool($this->bright, fn () => StaffMember::query()->count());
    expect($total)->toBeGreaterThanOrEqual(3);

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/reports/staff-accounts?page=2')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('result.pagination.currentPage', 2)->where('result.pagination.total', $total)
            ->where('result.pagination.lastPage', (int) ceil($total / 2))->has('result.rows', min(2, $total - 2)));

    $rows = p14Download($this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/reports/staff-accounts/export?format=csv')->assertOk());
    expect(collect($rows)->filter(fn ($r) => str_starts_with((string) ($r[0] ?? ''), 'Staff Member'))->count())->toBe(3);

    config(['reports.export_max_rows' => 2]);
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/reports/staff-accounts/export?format=csv')->assertSessionHasErrors('format');
});

it('exports the report on screen as CSV, Excel and PDF, and records each export without its figures', function () {
    $csv = p14Download($this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/reports/students-population/export?format=csv')->assertOk()->assertDownload());
    $flat = collect($csv)->map(fn ($r) => implode('|', array_map('strval', $r)))->implode("\n");
    expect($flat)->toContain('Student population')->toContain('Bright Future Academy')->toContain('Whole school')
        ->toContain('Status|Female|Male|Gender not recorded|Students')->toContain('Active|');

    $xlsx = p14Download($this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/reports/students-population/export?format=xlsx')->assertOk(), 'xlsx');
    expect(collect($xlsx)->flatten()->implode(' '))->toContain('Student population');

    $pdf = $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/reports/students-population/export?format=pdf')->assertOk();
    expect($pdf->headers->get('Content-Type'))->toContain('application/pdf')
        ->and(str_starts_with($pdf->getContent(), '%PDF'))->toBeTrue()
        ->and($pdf->headers->get('Cache-Control'))->toContain('no-store');

    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/reports/students-population/export?format=doc')->assertSessionHasErrors('format');

    $logs = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'reports.exported')->get());
    expect($logs)->toHaveCount(3)
        ->and($logs->pluck('metadata.format')->all())->toBe(['csv', 'xlsx', 'pdf'])
        ->and($logs->first()->metadata)->toHaveKeys(['report', 'format', 'rows', 'filters'])
        ->and(json_encode($logs->first()->metadata))->not->toContain('Female');
    expect(inSchool($this->royal, fn () => SchoolAuditLog::query()->where('action', 'reports.exported')->count()))->toBe(0);
});

it('exports finance and inventory reports only with reports.export', function () {
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/finance/reports/collection-trend/export?format=csv')->assertOk()->assertDownload();
    $this->actingAs($this->owner)->get(BRIGHT_SCHOOL.'/inventory/reports/category-performance/export?format=pdf')->assertOk();

    // The bursar sees finance reports but has no reports.export.
    $bursar = schoolManager($this->bright, SchoolRole::Bursar);
    $this->actingAs($bursar)->get(BRIGHT_SCHOOL.'/finance/reports/collection-trend')->assertOk()->assertInertia(fn (Assert $page) => $page->where('exportFormats', []));
    $this->actingAs($bursar)->get(BRIGHT_SCHOOL.'/finance/reports/collection-trend/export?format=csv')->assertForbidden();
});

it('runs each report in a fixed number of queries, however many students there are', function () {
    $count = function () {
        DB::flushQueryLog();
        DB::enableQueryLog();
        p14Report($this, $this->owner, 'students-by-class');
        p14Report($this, $this->owner, 'attendance-by-student', ['class' => $this->f['basic1']->id], ['page' => 1, 'perPage' => 50]);
        p14Report($this, $this->owner, 'staff-accounts', [], ['page' => 1, 'perPage' => 50]);
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $queries;
    };

    // One staff member first: a paginator with no rows skips its row query, which would make the first count lower.
    makeTeacher($this->bright, $this->owner, 'First', 'Teacher');
    $before = $count();
    foreach (range(1, 6) as $n) {
        enrolStudent($this->bright, $this->owner, $this->f['basic1'], $this->f['brightYear'], 'Extra', "Pupil {$n}", $this->f['streamA']);
        makeTeacher($this->bright, $this->owner, 'Extra', "Teacher {$n}");
    }

    expect($count())->toBe($before);
});
