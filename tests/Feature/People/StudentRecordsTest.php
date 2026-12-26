<?php

use App\Enums\People\StudentStatus;
use App\Enums\SchoolRole;
use App\Models\Audit\SchoolAuditLog;
use App\Models\People\Student;
use App\Models\People\StudentClassAssignment;
use App\Services\Students\StudentService;
use App\Services\Students\StudentStatusService;
use Illuminate\Auth\Access\AuthorizationException;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->fixture = peopleSchools(capacity: 10, royalSubscribed: true);
    $this->bright = $this->fixture['bright'];
    $this->royal = $this->fixture['royal'];
    $this->year = $this->fixture['brightYear'];
    $this->manager = schoolManager($this->bright);
    $this->class = makeClass($this->bright);
});

it('generates admission numbers per school in the configured format and ignores numbers typed by the browser', function () {
    $first = admitStudent($this->bright, $this->manager, $this->class, $this->year);
    $second = makeApplicant($this->bright, $this->manager);
    $royal = makeApplicant($this->royal, schoolManager($this->royal));

    expect($first->admission_number)->toBe('ADM/2026/0001')
        ->and($second->admission_number)->toBe('ADM/2026/0002')
        ->and($royal->admission_number)->toBe('ADM/2026/0001');

    // Manual numbers are refused unless the school allows them.
    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL.'/students', ['first_name' => 'Abena', 'last_name' => 'Ofori', 'gender' => 'female', 'admission_number' => 'X-1'])
        ->assertSessionHasErrors(['admission_number' => 'This school assigns admission numbers automatically.']);

    peopleSettings($this->bright, $this->manager, ['admission_prefix' => 'BFA', 'admission_include_year' => false, 'admission_digits' => 5, 'admission_separator' => '-', 'allow_manual_admission_numbers' => true]);

    expect(makeApplicant($this->bright, $this->manager)->admission_number)->toBe('BFA-00001');

    $this->post(BRIGHT_SCHOOL.'/students', ['first_name' => 'Abena', 'last_name' => 'Ofori', 'gender' => 'female', 'admission_number' => 'bfa-00002'])->assertSessionHasNoErrors();
    $this->post(BRIGHT_SCHOOL.'/students', ['first_name' => 'Kwesi', 'last_name' => 'Ofori', 'gender' => 'male', 'admission_number' => 'BFA-00002'])
        ->assertSessionHasErrors(['admission_number' => 'This admission number is already used in your school.']);
    $this->post(BRIGHT_SCHOOL.'/students', ['first_name' => 'Kwesi', 'last_name' => 'Ofori', 'gender' => 'male', 'admission_number' => 'BAD NUMBER'])
        ->assertSessionHasErrors('admission_number');

    // The generator skips a number that was taken by hand.
    expect(makeApplicant($this->bright, $this->manager)->admission_number)->toBe('BFA-00003');
});

it('never trusts a school_id sent by the browser', function () {
    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL.'/students', [
        'first_name' => 'Abena', 'last_name' => 'Ofori', 'gender' => 'female', 'school_id' => $this->royal->id,
    ])->assertSessionHasNoErrors();

    $student = inPlatform(fn () => Student::withoutSchoolScope()->where('first_name', 'Abena')->sole());
    expect($student->school_id)->toBe($this->bright->id);
});

it('hides other schools\' students: their URLs return 404 and their records cannot be changed', function () {
    $royalStudent = makeApplicant($this->royal, schoolManager($this->royal));
    $this->actingAs($this->manager);

    $this->get(BRIGHT_SCHOOL."/students/{$royalStudent->public_id}")->assertNotFound();
    $this->put(BRIGHT_SCHOOL."/students/{$royalStudent->public_id}", ['first_name' => 'Changed', 'last_name' => 'X', 'gender' => 'male'])->assertNotFound();
    $this->delete(BRIGHT_SCHOOL."/students/{$royalStudent->public_id}", ['reason' => 'Mistake'])->assertNotFound();
    $this->post(BRIGHT_SCHOOL."/students/{$royalStudent->public_id}/enrol", ['academic_year_id' => $this->year->id, 'school_class_id' => $this->class->id])->assertNotFound();

    // A Bright Future student cannot be admitted into Royal Academy's class by changing the ids.
    $applicant = makeApplicant($this->bright, $this->manager);
    $royalClass = makeClass($this->royal);
    $this->post(BRIGHT_SCHOOL."/students/{$applicant->public_id}/enrol", ['academic_year_id' => $this->fixture['royalYear']->id, 'school_class_id' => $royalClass->id])
        ->assertSessionHasErrors(['academic_year_id' => 'Choose an academic year.', 'school_class_id' => 'Choose a class.']);

    expect(inSchool($this->royal, fn () => Student::query()->sole()->first_name))->toBe('Ama');
});

it('moves students through the allowed statuses only, keeping the enrolment history', function () {
    $student = admitStudent($this->bright, $this->manager, $this->class, $this->year);
    $this->actingAs($this->manager);
    $status = fn (string $to) => $this->post(BRIGHT_SCHOOL."/students/{$student->public_id}/status", ['status' => $to, 'reason' => 'Board decision']);

    $status('suspended')->assertSessionHasNoErrors();
    $status('active')->assertSessionHasNoErrors();
    $status('graduated')->assertSessionHasNoErrors();
    $status('suspended')->assertSessionHasErrors(['status' => 'A student who is Graduated cannot become Suspended.']);
    $status('active')->assertSessionHasErrors(['status' => 'Re-enrol the student to make them active again.']);

    $applicant = makeApplicant($this->bright, $this->manager);
    $this->post(BRIGHT_SCHOOL."/students/{$applicant->public_id}/status", ['status' => 'active', 'reason' => 'Board decision'])
        ->assertSessionHasErrors(['status' => 'Admit the student by enrolling them in a class.']);
    $this->post(BRIGHT_SCHOOL."/students/{$applicant->public_id}/status", ['status' => 'suspended', 'reason' => 'x'])->assertSessionHasErrors('reason');

    $student->refresh();
    $enrolment = inSchool($this->bright, fn () => $student->enrolments()->sole());
    expect($student->status)->toBe(StudentStatus::Graduated)
        ->and($enrolment->status->value)->toBe('completed')
        ->and(inSchool($this->bright, fn () => StudentClassAssignment::query()->where('student_enrolment_id', $enrolment->id)->whereNull('effective_to')->exists()))->toBeFalse();

    $logs = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'students.status_changed')->pluck('metadata'));
    expect($logs)->toHaveCount(3)
        ->and($logs->last())->toMatchArray(['from' => 'active', 'to' => 'graduated', 'reason' => 'Board decision']);
});

it('records class and stream changes as history', function () {
    $streamed = makeClass($this->bright, 'Basic 2', streams: ['A', 'B']);
    [$a, $b] = inSchool($this->bright, fn () => $streamed->streams()->orderBy('name')->get()->all());
    $student = admitStudent($this->bright, $this->manager, $this->class, $this->year);
    $this->actingAs($this->manager);

    $this->post(BRIGHT_SCHOOL."/students/{$student->public_id}/class", ['school_class_id' => $streamed->id, 'reason' => 'Placement test'])
        ->assertSessionHasErrors(['class_stream_id' => 'Choose a stream: this class is divided into streams.']);
    $this->post(BRIGHT_SCHOOL."/students/{$student->public_id}/class", ['school_class_id' => $streamed->id, 'class_stream_id' => $a->id, 'reason' => 'Placement test'])->assertSessionHasNoErrors();
    $this->travel(1)->days();
    $this->post(BRIGHT_SCHOOL."/students/{$student->public_id}/class", ['school_class_id' => $streamed->id, 'class_stream_id' => $b->id, 'reason' => 'Balancing streams'])->assertSessionHasNoErrors();
    $this->post(BRIGHT_SCHOOL."/students/{$student->public_id}/class", ['school_class_id' => $streamed->id, 'class_stream_id' => $b->id, 'reason' => 'Again'])
        ->assertSessionHasErrors(['school_class_id' => 'The student is already in this class and stream.']);

    $history = inSchool($this->bright, fn () => StudentClassAssignment::query()->orderBy('id')->get());
    expect($history)->toHaveCount(3)
        ->and($history->pluck('class_stream_id')->all())->toBe([null, $a->id, $b->id])
        ->and($history->pluck('reason')->all())->toBe(['Admission', 'Placement test', 'Balancing streams'])
        ->and($history->whereNull('effective_to'))->toHaveCount(1);
});

it('deletes only applicants who were never enrolled, softly and with a reason', function () {
    $applicant = makeApplicant($this->bright, $this->manager);
    $admitted = admitStudent($this->bright, $this->manager, $this->class, $this->year);
    $this->actingAs($this->manager);

    $this->delete(BRIGHT_SCHOOL."/students/{$applicant->public_id}")->assertSessionHasErrors('reason');
    $this->delete(BRIGHT_SCHOOL."/students/{$admitted->public_id}", ['reason' => 'Duplicate record'])
        ->assertSessionHasErrors(['student' => 'Students with enrolment history cannot be deleted. Change their status instead.']);
    $this->delete(BRIGHT_SCHOOL."/students/{$applicant->public_id}", ['reason' => 'Duplicate record'])->assertRedirect('/school/students');

    expect(inSchool($this->bright, fn () => Student::withTrashed()->find($applicant->id)?->trashed()))->toBeTrue()
        ->and(inSchool($this->bright, fn () => Student::query()->find($admitted->id)))->not->toBeNull()
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'students.deleted')->sole()->metadata['reason']))->toBe('Duplicate record');

    // A deleted record's number is never handed out again.
    expect(makeApplicant($this->bright, $this->manager)->admission_number)->toBe('ADM/2026/0003');
});

it('shows medical and support details only to holders of students.view_sensitive and never logs them', function () {
    $student = makeApplicant($this->bright, $this->manager, ['medical_information' => 'Severe nut allergy', 'support_needs' => 'Hearing aid']);
    // Phase 12: a teacher reaches only the students of their own classes (an applicant is in none), so the viewer
    // without students.view_sensitive is an admissions officer, who sees every student of the school.
    $viewer = schoolManager($this->bright, SchoolRole::AdmissionsOfficer);

    $this->actingAs($viewer)->get(BRIGHT_SCHOOL."/students/{$student->public_id}")->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('school/students/show')
            ->where('student.sensitiveVisible', false)->where('student.medicalInformation', null)->where('student.supportNeeds', null));
    $this->actingAs($this->manager)->get(BRIGHT_SCHOOL."/students/{$student->public_id}")
        ->assertInertia(fn (AssertableInertia $page) => $page->where('student.medicalInformation', 'Severe nut allergy'));

    // A user without the permission cannot write them either (the values are dropped).
    $officer = schoolManager($this->bright, SchoolRole::AdmissionsOfficer);
    inSchool($this->bright, fn () => app(StudentService::class)->update($officer, $student, ['first_name' => 'Ama', 'last_name' => 'Owusu', 'gender' => 'female', 'medical_information' => 'Overwritten']));
    expect(inSchool($this->bright, fn () => $student->fresh()->medical_information))->toBe('Severe nut allergy');

    $this->actingAs($this->manager)->put(BRIGHT_SCHOOL."/students/{$student->public_id}", ['first_name' => 'Ama', 'last_name' => 'Owusu', 'gender' => 'female', 'medical_information' => 'Asthma'])->assertSessionHasNoErrors();
    $audit = json_encode(inSchool($this->bright, fn () => SchoolAuditLog::query()->pluck('metadata')));
    expect($audit)->not->toContain('nut allergy')->not->toContain('Asthma')->not->toContain('Hearing aid')
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'students.updated')->sole()->metadata))->toBe(['fields' => ['medical_information']]);
});

it('limits student pages and actions to the matching permissions', function () {
    $teacher = schoolManager($this->bright, SchoolRole::Teacher);
    $student = admitStudent($this->bright, $this->manager, $this->class, $this->year);

    // Guests are sent to sign in; nothing is public.
    $this->get(BRIGHT_SCHOOL."/students/{$student->public_id}")->assertRedirect();
    $this->get(BRIGHT_SCHOOL.'/students/export?format=csv')->assertRedirect();

    $this->actingAs($teacher);
    // Phase 12: a teacher lists only the students of their own classes: none until they are given one.
    $this->get(BRIGHT_SCHOOL.'/students')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('school/students/index')->has('students.data', 0));
    $this->get(BRIGHT_SCHOOL."/students/{$student->public_id}")->assertNotFound();
    $staff = makeTeacher($this->bright, $this->manager);
    inSchool($this->bright, function () use ($staff, $teacher) {
        $staff->forceFill(['user_id' => $teacher->id])->save();
        $this->class->forceFill(['class_teacher_id' => $staff->id])->save();
    });
    $this->get(BRIGHT_SCHOOL.'/students')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->has('students.data', 1));
    $this->get(BRIGHT_SCHOOL."/students/{$student->public_id}")->assertOk();
    $this->get(BRIGHT_SCHOOL.'/students/create')->assertForbidden();
    $this->post(BRIGHT_SCHOOL.'/students', ['first_name' => 'A', 'last_name' => 'B', 'gender' => 'male'])->assertForbidden();
    $this->post(BRIGHT_SCHOOL."/students/{$student->public_id}/status", ['status' => 'withdrawn', 'reason' => 'Left'])->assertForbidden();
    $this->get(BRIGHT_SCHOOL.'/admissions')->assertForbidden();
    $this->get(BRIGHT_SCHOOL.'/students/export?format=csv')->assertForbidden();

    // The service checks again, whatever the route allowed.
    expect(fn () => inSchool($this->bright, fn () => app(StudentStatusService::class)->change($teacher, $student, StudentStatus::Withdrawn, 'Left')))
        ->toThrow(AuthorizationException::class);
});

it('searches, filters and paginates on the server', function () {
    $other = makeClass($this->bright, 'Basic 2');
    admitStudent($this->bright, $this->manager, $this->class, $this->year, ['first_name' => 'Kofi', 'last_name' => 'Mensah']);
    admitStudent($this->bright, $this->manager, $other, $this->year, ['first_name' => 'Efua', 'last_name' => 'Mensah', 'gender' => 'female']);
    makeApplicant($this->bright, $this->manager, ['first_name' => 'Yaw', 'last_name' => '100%_Owusu']);
    $this->actingAs($this->manager);

    $names = fn (string $query) => collect($this->get(BRIGHT_SCHOOL.'/students'.$query)->assertOk()->viewData('page')['props']['students']['data'])->pluck('name')->sort()->values()->all();

    expect($names('?search=mensah'))->toBe(['Efua Mensah', 'Kofi Mensah'])
        ->and($names('?status=applicant'))->toBe(['Yaw 100%_Owusu'])
        ->and($names("?class={$other->id}"))->toBe(['Efua Mensah'])
        ->and($names('?gender=female&search=mensah'))->toBe(['Efua Mensah'])
        ->and($names('?search=%25'))->toBe(['Yaw 100%_Owusu'])
        ->and($names('?search=ADM/2026/0002'))->toBe(['Efua Mensah']);

    $this->get(BRIGHT_SCHOOL.'/students?status=nonsense')->assertSessionHasErrors('status');
});
