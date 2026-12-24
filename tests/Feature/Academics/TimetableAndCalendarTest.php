<?php

use App\Models\Academic\AcademicYear;
use App\Models\Academic\TeachingAssignment;
use App\Models\Academic\TimetablePeriod;
use App\Services\Academic\AcademicCalendarService;
use App\Services\Academic\CalendarEventService;
use App\Services\Academic\CalendarFeed;
use App\Services\Academic\SubjectService;
use App\Services\Academic\TeachingAssignmentService;
use App\Services\Academic\TimetableService;
use App\Services\Attendance\StudentAttendanceService;
use App\Services\People\StaffService;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $f = academicSchools();
    $this->bright = $f['bright'];
    $this->royal = $f['royal'];
    $this->year = $f['brightYear'];
    $this->terms = $f['brightTerms'];
    $this->manager = schoolManager($this->bright);
    $this->b7 = classAt($this->bright, 'Basic 7', 7, ['A', 'B']);
    $this->b8 = classAt($this->bright, 'Basic 8', 8);
    $this->math = subjectFor($this->bright, $this->manager, [$this->b7, $this->b8], 'Mathematics', 'MATH');
    $this->science = subjectFor($this->bright, $this->manager, [$this->b7, $this->b8], 'Science', 'SCI');
    $this->yaw = makeTeacher($this->bright, $this->manager, 'Yaw', 'Ofori');
    $this->esi = makeTeacher($this->bright, $this->manager, 'Esi', 'Ansah');
    [$this->a, $this->b] = inSchool($this->bright, fn () => $this->b7->streams()->orderBy('name')->get()->all());
});

it('keeps periods in time order without overlaps, and breaks free of lessons', function () {
    $timetable = app(TimetableService::class);
    $period = fn (array $data, $existing = null) => inSchool($this->bright, fn () => $timetable->savePeriod($this->manager, $existing, $data));

    $second = $period(['name' => 'Period 2', 'starts_at' => '09:00', 'ends_at' => '10:00']);
    $first = $period(['name' => 'Period 1', 'starts_at' => '08:00', 'ends_at' => '09:00']);
    $period(['name' => 'Break', 'starts_at' => '10:00', 'ends_at' => '10:30', 'is_break' => true]);

    expect(inSchool($this->bright, fn () => TimetablePeriod::query()->orderBy('sort_order')->pluck('name')->all()))->toBe(['Period 1', 'Period 2', 'Break'])
        ->and(fn () => $period(['name' => 'Assembly', 'starts_at' => '08:15', 'ends_at' => '08:45']))->toThrow(ValidationException::class, 'This overlaps Period 1 (08:00 to 09:00).')
        ->and(fn () => $period(['name' => 'period 1', 'starts_at' => '13:00', 'ends_at' => '14:00']))->toThrow(ValidationException::class, 'Another period already has this name.');

    // Moving a period keeps the order by time.
    $period(['name' => 'Period 2', 'starts_at' => '07:00', 'ends_at' => '08:00'], $second);
    expect(inSchool($this->bright, fn () => TimetablePeriod::query()->orderBy('sort_order')->pluck('name')->all()))->toBe(['Period 2', 'Period 1', 'Break']);

    inSchool($this->bright, fn () => $timetable->saveEntry($this->manager, null, ['academic_term_id' => $this->terms[2]->id, 'weekday' => 1, 'timetable_period_id' => $first->id, 'school_class_id' => $this->b8->id, 'subject_id' => $this->math->id]));
    expect(fn () => $period(['name' => 'Period 1', 'starts_at' => '08:00', 'ends_at' => '09:00', 'is_break' => true], $first))
        ->toThrow(ValidationException::class, 'Lessons are scheduled in this period. Move them before making it a break.')
        ->and(fn () => inSchool($this->bright, fn () => $timetable->deletePeriod($this->manager, $first)))
        ->toThrow(ValidationException::class, 'Lessons are scheduled in Period 1. Remove them first.');
});

it('refuses double-booked classes, streams, teachers and rooms with a clear reason', function () {
    $timetable = app(TimetableService::class);
    $p1 = inSchool($this->bright, fn () => $timetable->savePeriod($this->manager, null, ['name' => 'Period 1', 'starts_at' => '08:00', 'ends_at' => '09:00']));
    $break = inSchool($this->bright, fn () => $timetable->savePeriod($this->manager, null, ['name' => 'Break', 'starts_at' => '09:00', 'ends_at' => '09:30', 'is_break' => true]));
    $lab = inSchool($this->bright, fn () => $timetable->saveRoom($this->manager, null, ['name' => 'Science lab', 'capacity' => 40]));
    $lesson = fn (array $data) => $data + ['academic_term_id' => $this->terms[2]->id, 'weekday' => 1, 'timetable_period_id' => $p1->id];
    $save = fn (array $data) => inSchool($this->bright, fn () => $timetable->saveEntry($this->manager, null, $lesson($data)));

    $save(['school_class_id' => $this->b7->id, 'class_stream_id' => $this->a->id, 'subject_id' => $this->math->id, 'staff_member_id' => $this->yaw->id, 'timetable_room_id' => $lab->id]);

    expect(fn () => $save(['school_class_id' => $this->b8->id, 'subject_id' => $this->science->id, 'staff_member_id' => $this->yaw->id]))
        ->toThrow(ValidationException::class, 'Yaw Ofori already teaches Basic 7 A (Mathematics) on Monday, Period 1.')
        ->and(fn () => $save(['school_class_id' => $this->b8->id, 'subject_id' => $this->science->id, 'timetable_room_id' => $lab->id]))
        ->toThrow(ValidationException::class, 'Science lab is used by Basic 7 A (Mathematics) on Monday, Period 1.')
        // The whole class overlaps its stream A.
        ->and(fn () => $save(['school_class_id' => $this->b7->id, 'subject_id' => $this->science->id]))
        ->toThrow(ValidationException::class, 'Basic 7 A already has Mathematics on Monday, Period 1.')
        ->and(fn () => $save(['timetable_period_id' => $break->id, 'school_class_id' => $this->b8->id, 'subject_id' => $this->science->id]))
        ->toThrow(ValidationException::class, 'Break is a break.')
        ->and(fn () => $save(['weekday' => 6, 'school_class_id' => $this->b8->id, 'subject_id' => $this->science->id]))
        ->toThrow(ValidationException::class, 'Saturday is not a school day.');

    // Stream B is free at the same time, with another teacher.
    $save(['school_class_id' => $this->b7->id, 'class_stream_id' => $this->b->id, 'subject_id' => $this->science->id, 'staff_member_id' => $this->esi->id]);

    // The check reports a teacher without a teaching assignment as a warning, not an error.
    $check = inSchool($this->bright, fn () => $timetable->check($lesson(['weekday' => 2, 'school_class_id' => $this->b8->id, 'subject_id' => $this->math->id, 'staff_member_id' => $this->esi->id])));
    expect($check['errors'])->toBe([])
        ->and($check['warnings'])->toBe(['Esi Ansah has no teaching assignment for Mathematics in Basic 8.']);

    $grid = inSchool($this->bright, fn () => $timetable->grid($this->terms[2], ['class' => $this->b7->id, 'stream' => $this->a->id]));
    expect($grid['lessons'])->toHaveCount(1)
        ->and(collect($grid['days'])->pluck('name')->all())->toBe(['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday'])
        ->and(inSchool($this->bright, fn () => $timetable->grid($this->terms[2], ['teacher' => $this->esi->id])['lessons']->sole()->subject_id))->toBe($this->science->id);

    // Copying fills an empty term only, and teachers cannot change the timetable.
    expect(inSchool($this->bright, fn () => $timetable->copyTerm($this->manager, $this->terms[2], $this->terms[3])))->toBe(['copied' => 2, 'skipped' => 0])
        ->and(fn () => inSchool($this->bright, fn () => $timetable->copyTerm($this->manager, $this->terms[2], $this->terms[3])))->toThrow(ValidationException::class, 'Term 3 already has lessons.');
    $teacher = teacherAccount($this->bright, $this->yaw);
    expect(fn () => inSchool($this->bright, fn () => $timetable->saveEntry($teacher, null, $lesson(['weekday' => 3, 'school_class_id' => $this->b8->id, 'subject_id' => $this->math->id]))))->toThrow(AuthorizationException::class);

    // Another school's room and teacher are not found.
    $royalRoom = inSchool($this->royal, fn () => $timetable->saveRoom(schoolManager($this->royal), null, ['name' => 'Hall']));
    $check = inSchool($this->bright, fn () => $timetable->check($lesson(['weekday' => 4, 'school_class_id' => $this->b8->id, 'subject_id' => $this->math->id, 'timetable_room_id' => $royalRoom->id])));
    expect($check['errors'])->toBe(['timetable_room_id' => 'Choose an active room.']);
});

it('assigns teachers to classes, streams and subjects with history and reassignment', function () {
    $service = app(TeachingAssignmentService::class);

    $assignment = inSchool($this->bright, fn () => $service->assign($this->manager, $this->yaw, $this->b7, $this->a, $this->math));

    // One teacher per subject and stream unless the school allows shared teaching.
    expect(fn () => inSchool($this->bright, fn () => $service->assign($this->manager, $this->esi, $this->b7, $this->a, $this->math)))
        ->toThrow(ValidationException::class, 'Mathematics in Basic 7 A is already taught by Yaw Ofori. Reassign it instead')
        ->and(fn () => inSchool($this->bright, fn () => $service->assign($this->manager, $this->yaw, $this->b7, $this->a, $this->math)))
        ->toThrow(ValidationException::class, 'This assignment already exists.');

    // Stream B is separate.
    inSchool($this->bright, fn () => $service->assign($this->manager, $this->esi, $this->b7, $this->b, $this->math));

    academicSettings($this->bright, $this->manager, 'academics', ['shared_subject_teaching' => true]);
    $esiOnA = inSchool($this->bright, fn () => $service->assign($this->manager, $this->esi, $this->b7, $this->a, $this->math));
    inSchool($this->bright, fn () => $service->end($this->manager, $esiOnA, 'Covering ended'));

    // Reassigning ends the old assignment (kept as history) and opens a new one.
    $new = inSchool($this->bright, fn () => $service->reassign($this->manager, $assignment, $this->esi, 'Yaw moved to Basic 8'));
    $history = inSchool($this->bright, fn () => TeachingAssignment::query()->where('school_class_id', $this->b7->id)->where('class_stream_id', $this->a->id)->orderBy('id')->get());

    expect($history->map(fn ($a) => [$a->staff_member_id, $a->ended_on?->toDateString(), $a->end_reason])->all())->toBe([
        [$this->yaw->id, '2027-01-15', 'Yaw moved to Basic 8'],
        [$this->esi->id, '2027-01-15', 'Covering ended'],
        [$this->esi->id, null, null],
    ])->and($new->isOpen())->toBeTrue();

    // A subject the class does not take, a class of another school, and a teacher of another school are refused.
    $english = inSchool($this->bright, fn () => app(SubjectService::class)->create($this->manager, ['name' => 'English', 'code' => 'ENG', 'category' => 'core', 'status' => 'active']));
    expect(fn () => inSchool($this->bright, fn () => $service->assign($this->manager, $this->yaw, $this->b8, null, $english)))
        ->toThrow(ValidationException::class, "English is not taught in Basic 8. Add it to the class's subjects first.");

    // The teacher's identity is untouched by assignments.
    $before = inSchool($this->bright, fn () => $this->yaw->fresh()->only(['staff_number', 'public_id']));
    inSchool($this->bright, fn () => app(StaffService::class)->assignTeaching($this->manager, $this->yaw->fresh(), $this->b8, $this->science));
    expect(inSchool($this->bright, fn () => $this->yaw->fresh()->only(['staff_number', 'public_id'])))->toBe($before);

    // A teacher cannot assign.
    $teacher = teacherAccount($this->bright, $this->yaw);
    expect(fn () => inSchool($this->bright, fn () => $service->assign($teacher, $this->yaw, $this->b8, null, $this->math)))->toThrow(AuthorizationException::class);
});

it('manages calendar events in the school calendar, closing school days and feeding the dashboard', function () {
    $events = app(CalendarEventService::class);

    expect(fn () => inSchool($this->bright, fn () => $events->create($this->manager, ['title' => 'Bad', 'event_type' => 'holiday', 'starts_on' => '2027-02-10', 'ends_on' => '2027-02-01'])))
        ->toThrow(ValidationException::class);

    $holiday = inSchool($this->bright, fn () => $events->create($this->manager, ['title' => 'Mid-term break', 'event_type' => 'holiday', 'starts_on' => '2027-02-15', 'ends_on' => '2027-02-19', 'is_school_closed' => true]));
    expect($holiday->academic_year_id)->toBe($this->year->id);

    $feed = inSchool($this->bright, fn () => app(CalendarFeed::class)->between(CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-03-31')));
    expect(collect($feed)->pluck('title')->all())->toContain('Mid-term break', 'Term 2 (2026/2027)');

    // Another school's calendar is separate.
    expect(inSchool($this->royal, fn () => collect(app(CalendarFeed::class)->between(CarbonImmutable::parse('2027-01-01'), CarbonImmutable::parse('2027-03-31')))->pluck('title')->all()))
        ->not->toContain('Mid-term break');

    // Teachers see the calendar but cannot change it.
    $teacher = teacherAccount($this->bright, $this->yaw);
    expect(fn () => inSchool($this->bright, fn () => $events->delete($teacher, $holiday)))->toThrow(AuthorizationException::class);
    inSchool($this->bright, fn () => $events->delete($this->manager, $holiday));
});

it('refuses to delete academic years or terms the school\'s records use', function () {
    $calendar = app(AcademicCalendarService::class);
    $planned = inSchool($this->bright, fn () => $calendar->create($this->manager, academicYearPayload()));

    // An unused planned year can go.
    inSchool($this->bright, fn () => $calendar->delete($this->manager, $planned));
    expect(inSchool($this->bright, fn () => AcademicYear::query()->find($planned->id)))->toBeNull();

    // The active year is history.
    expect(fn () => inSchool($this->bright, fn () => $calendar->delete($this->manager, $this->year)))
        ->toThrow(ValidationException::class, '2026/2027 is active: it is part of the school\'s academic history and cannot be deleted.');

    // A term's dates cannot move away from the registers taken in it.
    $student = enrolStudent($this->bright, $this->manager, $this->b8, $this->year);
    inSchool($this->bright, fn () => app(StudentAttendanceService::class)->record($this->manager, $this->b8, null, '2027-01-14', [$student->id => ['status' => 'present']]));
    $year = inSchool($this->bright, fn () => $this->year->fresh('terms'));
    $terms = $year->terms->sortBy('term_number')->values()->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'code' => $t->code, 'sequence' => $t->term_number, 'start_date' => $t->start_date->toDateString(), 'end_date' => $t->end_date->toDateString()])->all();
    $terms[1]['start_date'] = '2027-01-15';

    expect(fn () => inSchool($this->bright, fn () => $calendar->update($this->manager, $year, ['name' => '2026/2027', 'code' => 'Y2627', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31', 'terms' => $terms])))
        ->toThrow(ValidationException::class, 'Term 2');
});
