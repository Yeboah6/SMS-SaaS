<?php

use App\Enums\Academic\AttendanceStatus;
use App\Enums\People\EmploymentStatus;
use App\Enums\SchoolRole;
use App\Models\Academic\AcademicTerm;
use App\Models\Attendance\AttendanceCorrection;
use App\Models\Attendance\AttendanceSession;
use App\Models\Attendance\StaffAttendance;
use App\Models\Attendance\StudentAttendance;
use App\Services\Academic\CalendarEventService;
use App\Services\Attendance\AttendanceSummary;
use App\Services\Attendance\StaffAttendanceService;
use App\Services\Attendance\StudentAttendanceService;
use App\Services\Students\EnrolmentService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $f = academicSchools();
    $this->bright = $f['bright'];
    $this->royal = $f['royal'];
    $this->year = $f['brightYear'];
    $this->manager = schoolManager($this->bright);
    $this->class = classAt($this->bright, 'Basic 4', 4);
    $this->ama = enrolStudent($this->bright, $this->manager, $this->class, $this->year, 'Ama', 'Boateng');
    $this->kofi = enrolStudent($this->bright, $this->manager, $this->class, $this->year, 'Kofi', 'Asante');
    $this->service = app(StudentAttendanceService::class);
});

it('records a whole register once per class and day, with every student marked', function () {
    $marks = [$this->ama->id => ['status' => 'present'], $this->kofi->id => ['status' => 'late', 'remarks' => 'Bus delayed']];

    expect(fn () => inSchool($this->bright, fn () => $this->service->record($this->manager, $this->class, null, '2027-01-14', [$this->ama->id => ['status' => 'present']])))
        ->toThrow(ValidationException::class, 'Mark Kofi Asante.')
        ->and(fn () => inSchool($this->bright, fn () => $this->service->record($this->manager, $this->class, null, '2027-01-14', [$this->ama->id => ['status' => 'present'], $this->kofi->id => ['status' => 'sick']])))
        // Sick is a valid status, but this school did not choose it in Settings -> Attendance.
        ->toThrow(ValidationException::class, "Choose one of the school's attendance statuses.");

    $session = inSchool($this->bright, fn () => $this->service->record($this->manager, $this->class, null, '2027-01-14', $marks));

    expect($session->academic_term_id)->toBe(inSchool($this->bright, fn () => AcademicTerm::query()->where('name', 'Term 2')->value('id')))
        ->and(inSchool($this->bright, fn () => StudentAttendance::query()->where('attendance_session_id', $session->id)->pluck('status', 'student_id')->map->value->all()))
        ->toEqual([$this->ama->id => 'present', $this->kofi->id => 'late']);

    expect(fn () => inSchool($this->bright, fn () => $this->service->record($this->manager, $this->class, null, '2027-01-14', $marks)))
        ->toThrow(ValidationException::class, 'Attendance for this register has already been recorded.');

    // Once the school offers sick, it can be used.
    academicSettings($this->bright, $this->manager, 'attendance', ['opening_time' => '07:30', 'closing_time' => '15:00', 'statuses' => ['present', 'absent', 'late', 'excused', 'sick']]);
    inSchool($this->bright, fn () => $this->service->record($this->manager, $this->class, null, '2027-01-15', [$this->ama->id => ['status' => 'sick'], $this->kofi->id => ['status' => 'excused']]));
    expect(inSchool($this->bright, fn () => AttendanceSession::query()->count()))->toBe(2);
});

it('takes attendance only on school days inside a term', function () {
    $marks = [$this->ama->id => ['status' => 'present'], $this->kofi->id => ['status' => 'present']];
    $record = fn (string $date) => inSchool($this->bright, fn () => $this->service->record($this->manager, $this->class, null, $date, $marks));

    expect(fn () => $record('2027-01-09'))->toThrow(ValidationException::class, 'Saturday is not a school day')
        ->and(fn () => $record('2027-01-18'))->toThrow(ValidationException::class, 'Attendance cannot be recorded for a future date.')
        ->and(fn () => $record('2027-01-04'))->toThrow(ValidationException::class, '4 Jan 2027 is not in any term');

    inSchool($this->bright, fn () => app(CalendarEventService::class)->create($this->manager, ['title' => 'Founders\' Day', 'event_type' => 'holiday', 'starts_on' => '2027-01-13', 'is_school_closed' => true]));
    expect(fn () => $record('2027-01-13'))->toThrow(ValidationException::class, "The school is closed on 13 Jan 2027 (Founders' Day).");

    // A class divided into streams keeps a register per stream.
    $streamed = classAt($this->bright, 'Basic 5', 5, ['Gold']);
    expect(fn () => inSchool($this->bright, fn () => $this->service->record($this->manager, $streamed, null, '2027-01-14', [])))
        ->toThrow(ValidationException::class, 'Basic 5 is divided into streams: take attendance for each stream.');
});

it('puts students on the registers of the class they were in that day', function () {
    $other = classAt($this->bright, 'Basic 5', 5);
    $enrolment = inSchool($this->bright, fn () => $this->kofi->enrolments()->sole());
    inSchool($this->bright, fn () => app(EnrolmentService::class)->changeClass($this->manager, $enrolment, $other->id, null, '2027-01-13', 'Moved up'));

    $names = fn ($class, string $date) => inSchool($this->bright, fn () => $this->service->register($this->manager, $class, null, CarbonImmutable::parse($date))['students']->map(fn ($r) => $r['student']->first_name)->all());

    expect($names($this->class, '2027-01-12'))->toBe(['Kofi', 'Ama'])
        ->and($names($this->class, '2027-01-13'))->toBe(['Ama'])
        ->and($names($other, '2027-01-13'))->toBe(['Kofi']);
});

it('lets teachers take attendance only for their own classes and keeps corrections with a reason', function () {
    $other = classAt($this->bright, 'Basic 6', 6);
    $classTeacher = makeTeacher($this->bright, $this->manager, 'Efua', 'Mensah');
    inSchool($this->bright, fn () => $this->class->forceFill(['class_teacher_id' => $classTeacher->id])->save());
    $teacher = teacherAccount($this->bright, $classTeacher, SchoolRole::ClassTeacher);
    $marks = [$this->ama->id => ['status' => 'present'], $this->kofi->id => ['status' => 'absent']];

    expect(fn () => inSchool($this->bright, fn () => $this->service->record($teacher, $other, null, '2027-01-14', [])))->toThrow(AuthorizationException::class)
        ->and(fn () => inSchool($this->bright, fn () => $this->service->register($teacher, $other, null, CarbonImmutable::parse('2027-01-14'))))->toThrow(AuthorizationException::class);

    $session = inSchool($this->bright, fn () => $this->service->record($teacher, $this->class, null, '2027-01-14', $marks));
    expect($session->taken_by)->toBe($teacher->id);

    // Teachers record; correcting needs attendance.correct and a reason.
    expect(fn () => inSchool($this->bright, fn () => $this->service->correct($teacher, $session, [$this->kofi->id => ['status' => 'present']], 'Arrived late')))->toThrow(AuthorizationException::class)
        ->and(fn () => inSchool($this->bright, fn () => $this->service->correct($this->manager, $session, [$this->kofi->id => ['status' => 'present']], 'no')))->toThrow(ValidationException::class, 'Give a reason');

    expect(inSchool($this->bright, fn () => $this->service->correct($this->manager, $session, [$this->kofi->id => ['status' => 'late'], $this->ama->id => ['status' => 'present']], 'Kofi arrived at 9am')))->toBe(1);
    $correction = inSchool($this->bright, fn () => AttendanceCorrection::query()->sole());

    expect([$correction->old_status, $correction->new_status, $correction->reason, $correction->corrected_by])
        ->toBe([AttendanceStatus::Absent, AttendanceStatus::Late, 'Kofi arrived at 9am', $this->manager->id]);

    // Another school's user cannot see or touch this register: the session is not even found there.
    expect(inSchool($this->royal, fn () => AttendanceSession::query()->find($session->id)))->toBeNull();
    $this->actingAs(schoolManager($this->royal))->get(ROYAL_SCHOOL.'/attendance/'.$session->public_id)->assertNotFound();
});

it('summarises attendance per student and class', function () {
    inSchool($this->bright, fn () => $this->service->record($this->manager, $this->class, null, '2027-01-14', [$this->ama->id => ['status' => 'present'], $this->kofi->id => ['status' => 'absent']]));
    inSchool($this->bright, fn () => $this->service->record($this->manager, $this->class, null, '2027-01-15', [$this->ama->id => ['status' => 'late'], $this->kofi->id => ['status' => 'present']]));
    $summary = app(AttendanceSummary::class);

    $students = inSchool($this->bright, fn () => $summary->students([$this->ama->id, $this->kofi->id], '2027-01-01', '2027-01-31'));
    expect($students[$this->ama->id])->toMatchArray(['total' => 2, 'attended' => 2, 'rate' => 100.0])
        ->and($students[$this->kofi->id])->toMatchArray(['total' => 2, 'attended' => 1, 'rate' => 50.0])
        ->and(inSchool($this->bright, fn () => $summary->classes(null, null, null))[0])->toMatchArray(['name' => 'Basic 4', 'registers' => 2, 'total' => 4, 'attended' => 3, 'rate' => 75.0]);
});

it('records staff attendance once per person and day, separate from employment status', function () {
    $staff = app(StaffAttendanceService::class);
    $yaw = makeTeacher($this->bright, $this->manager, 'Yaw', 'Ofori');
    $esi = makeTeacher($this->bright, $this->manager, 'Esi', 'Ansah');
    $left = makeTeacher($this->bright, $this->manager, 'Kojo', 'Addo');
    inSchool($this->bright, fn () => $left->forceFill(['employment_status' => EmploymentStatus::Resigned])->save());
    $royalTeacher = makeTeacher($this->royal, schoolManager($this->royal));

    $register = inSchool($this->bright, fn () => $staff->register($this->manager, CarbonImmutable::parse('2027-01-14')));
    expect($register->pluck('first_name')->all())->toBe(['Esi', 'Yaw']);

    expect(fn () => inSchool($this->bright, fn () => $staff->record($this->manager, '2027-01-14', [$royalTeacher->id => ['status' => 'present']])))
        ->toThrow(ValidationException::class, 'This person is not on the staff register for that day.')
        ->and(fn () => inSchool($this->bright, fn () => $staff->record($this->manager, '2027-01-14', [$yaw->id => ['status' => 'present', 'arrived_at' => '16:00', 'departed_at' => '08:00']])))
        ->toThrow(ValidationException::class, 'Departure cannot be before arrival.');

    inSchool($this->bright, fn () => $staff->record($this->manager, '2027-01-14', [$yaw->id => ['status' => 'present', 'arrived_at' => '07:40'], $esi->id => ['status' => 'absent']]));
    expect(fn () => inSchool($this->bright, fn () => $staff->record($this->manager, '2027-01-14', [$yaw->id => ['status' => 'present']])))
        ->toThrow(ValidationException::class, 'Yaw Ofori already has an entry for this day. Correct it instead.');

    $entry = inSchool($this->bright, fn () => StaffAttendance::query()->where('staff_member_id', $esi->id)->sole());
    inSchool($this->bright, fn () => $staff->correct($this->manager, $entry, ['status' => 'excused', 'remarks' => 'Workshop'], 'Approved district workshop'));

    expect(inSchool($this->bright, fn () => $entry->fresh()->status))->toBe(AttendanceStatus::Excused)
        ->and(inSchool($this->bright, fn () => $esi->fresh()->employment_status))->toBe(EmploymentStatus::Active)
        ->and(inSchool($this->bright, fn () => AttendanceCorrection::query()->whereNotNull('staff_attendance_id')->count()))->toBe(1);

    // A teacher can neither see nor record staff attendance.
    $teacher = teacherAccount($this->bright, $yaw);
    expect(fn () => inSchool($this->bright, fn () => $staff->register($teacher, CarbonImmutable::parse('2027-01-14'))))->toThrow(AuthorizationException::class)
        ->and(app(AttendanceSummary::class)->summarise(['present' => 3, 'late' => 1, 'absent' => 1]))->toMatchArray(['total' => 5, 'attended' => 4, 'rate' => 80.0]);
});
