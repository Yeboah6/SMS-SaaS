<?php

use App\Enums\Academic\ReportCardStatus;
use App\Enums\Permission;
use App\Enums\SchoolRole;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\CalendarEvent;
use App\Models\Academic\PromotionBatch;
use App\Models\Academic\TeachingAssignment;
use App\Models\Academic\TimetableEntry;
use App\Models\Academic\TimetablePeriod;
use App\Models\Attendance\AttendanceSession;
use App\Models\Attendance\StaffAttendance;
use App\Models\Examinations\AssessmentComponent;
use App\Models\Examinations\AssessmentMark;
use App\Models\Examinations\ExaminationPaper;
use App\Models\Examinations\ReportCard;
use App\Models\People\StudentEnrolment;
use App\Notifications\SchoolInvitationNotification;
use App\Services\Academic\CalendarEventService;
use App\Services\Academic\TeachingAssignmentService;
use App\Services\Academic\TimetableService;
use App\Services\Attendance\StaffAttendanceService;
use App\Services\Attendance\StudentAttendanceService;
use App\Services\Authorization\InvitationService;
use App\Services\Examinations\ExaminationScheduleService;
use App\Services\Examinations\ExaminationService;
use App\Services\Examinations\MarksService;
use App\Services\Examinations\ReportCardService;
use App\Services\Examinations\ResultPublicationService;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/*
| The academic pages over HTTP: every page renders from real records, permissions and teaching scope hold at the route
| and service level, and another school's records are not found.
*/

beforeEach(function () {
    $f = academicSchools();
    $this->bright = $f['bright'];
    $this->royal = $f['royal'];
    $this->year = $f['brightYear'];
    $this->terms = $f['brightTerms'];
    $this->manager = schoolManager($this->bright);
    $this->class = classAt($this->bright, 'Basic 7', 7);
    $this->other = classAt($this->bright, 'Basic 8', 8);
    $this->math = subjectFor($this->bright, $this->manager, [$this->class, $this->other], 'Mathematics', 'MATH');
    $this->english = subjectFor($this->bright, $this->manager, [$this->class], 'English', 'ENG');
    $this->ama = enrolStudent($this->bright, $this->manager, $this->class, $this->year, 'Ama', 'Boateng');
    $this->kofi = enrolStudent($this->bright, $this->manager, $this->class, $this->year, 'Kofi', 'Asante');
    $this->yaw = makeTeacher($this->bright, $this->manager, 'Yaw', 'Ofori');
    $this->exam = makeExamination($this->bright, $this->manager, $this->terms[2]);

    // Papers for both subjects of Basic 7, marks entry open.
    $this->papers = inSchool($this->bright, function () {
        app(ExaminationScheduleService::class)->generate($this->manager, $this->exam, $this->class);
        app(ExaminationService::class)->open($this->manager, $this->exam);

        return ExaminationPaper::query()->where('examination_id', $this->exam->id)->with('subject')->get()->keyBy(fn ($p) => $p->subject->code);
    });
});

/** Every student scores on every component of every paper, the papers are submitted and the results published. */
function publishAll($test): void
{
    inSchool($test->bright, function () use ($test) {
        $marks = app(MarksService::class);
        $components = AssessmentComponent::query()->where('examination_id', $test->exam->id)->pluck('id');

        foreach ($test->papers as $paper) {
            $entries = [];

            foreach ([$test->ama, $test->kofi] as $i => $student) {
                foreach ($components as $component) {
                    $entries[$student->id][$component] = ['status' => 'scored', 'score' => 30 + $i * 5];
                }
            }

            $marks->save($test->manager, $paper, $entries);
            $marks->submit($test->manager, $paper);
        }

        app(ResultPublicationService::class)->publish($test->manager, $test->exam->fresh());
    });
}

it('renders every academic page for a school leader from real records', function () {
    publishAll($this);
    $card = inSchool($this->bright, fn () => ReportCard::query()->where('student_id', $this->ama->id)->sole());
    $event = inSchool($this->bright, fn () => app(CalendarEventService::class)->create($this->manager, ['title' => 'Sports day', 'event_type' => 'school_event', 'starts_on' => '2027-01-29']));
    $math = $this->papers['MATH'];

    $this->actingAs($this->manager);
    $pages = [
        '/calendar' => 'school/calendar/index',
        '/calendar/create' => 'school/calendar/create',
        "/calendar/{$event->public_id}" => 'school/calendar/show',
        "/calendar/{$event->public_id}/edit" => 'school/calendar/edit',
        '/teaching-assignments' => 'school/teaching-assignments/index',
        '/teaching-assignments?view=class&status=ended' => 'school/teaching-assignments/index',
        '/attendance' => 'school/attendance/index',
        "/attendance/register?class={$this->class->id}&date=2027-01-14" => 'school/attendance/register',
        "/attendance/students/{$this->ama->public_id}" => 'school/attendance/student',
        '/staff-attendance' => 'school/staff-attendance/index',
        '/examinations' => 'school/examinations/index',
        '/examinations/create' => 'school/examinations/create',
        '/examinations/types' => 'school/examinations/types',
        "/examinations/{$this->exam->public_id}" => 'school/examinations/show',
        "/examinations/{$this->exam->public_id}/edit" => 'school/examinations/edit',
        "/examinations/{$this->exam->public_id}/papers/{$math->public_id}/marks" => 'school/examinations/marks',
        "/examinations/{$this->exam->public_id}/results" => 'school/examinations/results',
        "/examinations/{$this->exam->public_id}/results?view=class&class={$this->class->id}" => 'school/examinations/results',
        "/examinations/{$this->exam->public_id}/results?view=subject&subject={$this->math->id}" => 'school/examinations/results',
        "/examinations/{$this->exam->public_id}/report-cards" => 'school/examinations/report-cards',
        "/report-cards/{$card->public_id}" => 'school/report-cards/show',
        "/results/students/{$this->ama->public_id}" => 'school/results/student',
        '/timetable' => 'school/timetable/index',
        "/timetable?view=class&class={$this->class->id}" => 'school/timetable/index',
        "/timetable/print?view=class&class={$this->class->id}" => 'school/timetable/print',
        '/timetable/setup' => 'school/timetable/setup',
        '/promotions' => 'school/promotions/index',
        '/settings/academics' => 'school/settings/preferences',
        "/settings/academic-years/{$this->year->id}" => 'school/settings/academic-years/show',
    ];

    foreach (['student-attendance', 'staff-attendance', 'performance', 'promotions', 'teaching-load', 'timetable'] as $report) {
        $pages["/academic-reports?report={$report}"] = 'school/academic-reports/index';
    }

    foreach ($pages as $path => $component) {
        $this->get(BRIGHT_SCHOOL.$path)->assertOk()->assertInertia(fn (Assert $page) => $page->component($component));
    }

    // The pages carry the school's own figures.
    $this->get(BRIGHT_SCHOOL."/examinations/{$this->exam->public_id}/results?view=class&class={$this->class->id}")
        ->assertInertia(fn (Assert $page) => $page->where('published', true)->has('sheet.students', 2)->where('sheet.students.0.name', 'Kofi Asante'));
    $this->get(BRIGHT_SCHOOL.'/academic-reports?report=performance')
        ->assertInertia(fn (Assert $page) => $page->where('result.overall.count', 4)->has('result.bySubject', 2));
    $this->get(BRIGHT_SCHOOL."/report-cards/{$card->public_id}")
        ->assertInertia(fn (Assert $page) => $page->where('content.student.name', 'Ama Boateng')->has('content.subjects', 2)->where('can.headRemark', true));

    // The report card downloads as a PDF.
    $pdf = $this->get(BRIGHT_SCHOOL."/report-cards/{$card->public_id}/pdf")->assertOk();
    expect($pdf->headers->get('Content-Type'))->toBe('application/pdf')
        ->and(str_starts_with($pdf->getContent(), '%PDF-'))->toBeTrue();

    // The year's dates include today, which the settings page marks as current.
    $this->get(BRIGHT_SCHOOL."/settings/academic-years/{$this->year->id}")->assertInertia(fn (Assert $page) => $page->where('year.isCurrent', true)->where('year.terms.1.isCurrent', true));
});

it('keeps another school\'s academic records out of reach', function () {
    publishAll($this);
    [$card, $session, $entry, $lesson, $assignment, $event] = inSchool($this->bright, function () {
        $attendance = app(StudentAttendanceService::class);
        $session = $attendance->record($this->manager, $this->class, null, '2027-01-14', [
            $this->ama->id => ['status' => 'present'], $this->kofi->id => ['status' => 'absent'],
        ]);
        app(StaffAttendanceService::class)->record($this->manager, '2027-01-14', [$this->yaw->id => ['status' => 'present']]);
        $timetable = app(TimetableService::class);
        $period = $timetable->savePeriod($this->manager, null, ['name' => 'Period 1', 'starts_at' => '08:00', 'ends_at' => '09:00']);
        $lesson = $timetable->saveEntry($this->manager, null, ['academic_term_id' => $this->terms[2]->id, 'weekday' => 1, 'timetable_period_id' => $period->id, 'school_class_id' => $this->class->id, 'subject_id' => $this->math->id]);
        $assignment = app(TeachingAssignmentService::class)->assign($this->manager, $this->yaw, $this->class, null, $this->math);

        return [
            ReportCard::query()->where('student_id', $this->ama->id)->sole(),
            $session,
            StaffAttendance::query()->sole(),
            $lesson,
            $assignment,
            app(CalendarEventService::class)->create($this->manager, ['title' => 'Speech day', 'event_type' => 'school_event', 'starts_on' => '2027-02-05']),
        ];
    });
    $exam = $this->exam->public_id;
    $paper = $this->papers['MATH']->public_id;

    // Royal Academy's proprietor holds every permission, but only in Royal Academy.
    $this->actingAs(schoolManager($this->royal));

    foreach ([
        "/examinations/{$exam}", "/examinations/{$exam}/edit", "/examinations/{$exam}/results", "/examinations/{$exam}/report-cards",
        "/examinations/{$exam}/papers/{$paper}/marks", "/report-cards/{$card->public_id}", "/report-cards/{$card->public_id}/pdf",
        "/attendance/{$session->public_id}", "/attendance/students/{$this->ama->public_id}", "/results/students/{$this->ama->public_id}",
        "/calendar/{$event->public_id}", "/settings/academic-years/{$this->year->id}",
    ] as $path) {
        $this->get(ROYAL_SCHOOL.$path)->assertNotFound();
    }

    $this->put(ROYAL_SCHOOL."/examinations/{$exam}/papers/{$paper}/marks", ['marks' => [$this->ama->id => []]])->assertNotFound();
    $this->post(ROYAL_SCHOOL."/examinations/{$exam}/withdraw", ['reason' => 'Trying to withdraw another school'])->assertNotFound();
    $this->put(ROYAL_SCHOOL."/report-cards/{$card->public_id}/remarks", ['head_remark' => 'Not mine'])->assertNotFound();
    $this->put(ROYAL_SCHOOL."/attendance/{$session->public_id}", ['marks' => [$this->kofi->id => ['status' => 'present']], 'reason' => 'Not my school'])->assertNotFound();
    $this->put(ROYAL_SCHOOL."/staff-attendance/{$entry->id}", ['status' => 'absent', 'reason' => 'Not my school'])->assertNotFound();
    $this->put(ROYAL_SCHOOL."/timetable/lessons/{$lesson->id}", ['academic_term_id' => $this->terms[2]->id, 'weekday' => 2, 'timetable_period_id' => $lesson->timetable_period_id, 'school_class_id' => $this->class->id, 'subject_id' => $this->math->id])->assertNotFound();
    $this->delete(ROYAL_SCHOOL."/timetable/lessons/{$lesson->id}")->assertNotFound();
    $this->post(ROYAL_SCHOOL."/teaching-assignments/{$assignment->id}/end")->assertNotFound();
    $this->delete(ROYAL_SCHOOL."/calendar/{$event->public_id}")->assertNotFound();
    $this->delete(ROYAL_SCHOOL."/settings/academic-years/{$this->year->id}")->assertNotFound();

    // Ids posted in a body are looked up in Royal Academy and not found there either.
    $this->post(ROYAL_SCHOOL.'/attendance', ['school_class_id' => $this->class->id, 'date' => '2027-01-14', 'marks' => [$this->ama->id => ['status' => 'present']]])->assertNotFound();
    $this->post(ROYAL_SCHOOL.'/teaching-assignments', ['staff_member_id' => $this->yaw->id, 'school_class_id' => $this->class->id])->assertNotFound();

    // Nothing of Bright Future changed.
    inSchool($this->bright, function () use ($lesson, $assignment, $entry) {
        expect(TimetableEntry::query()->whereKey($lesson->id)->value('weekday'))->toBe(1)
            ->and(TeachingAssignment::query()->whereKey($assignment->id)->value('ended_on'))->toBeNull()
            ->and(StaffAttendance::query()->whereKey($entry->id)->value('status')->value)->toBe('present')
            ->and(CalendarEvent::query()->count())->toBe(1)
            ->and(AttendanceSession::query()->count())->toBe(1)
            ->and(AcademicYear::query()->whereKey($this->year->id)->exists())->toBeTrue();
    });
});

it('limits a teacher to the classes and subjects they teach, and hides unpublished results', function () {
    inSchool($this->bright, fn () => app(TeachingAssignmentService::class)->assign($this->manager, $this->yaw, $this->class, null, $this->math));
    $teacher = teacherAccount($this->bright, $this->yaw);
    $exam = $this->exam->public_id;
    $this->actingAs($teacher);

    // Marks: their own subject only.
    $this->get(BRIGHT_SCHOOL."/examinations/{$exam}/papers/{$this->papers['MATH']->public_id}/marks")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('can.edit', true)->has('students', 2));
    $this->get(BRIGHT_SCHOOL."/examinations/{$exam}/papers/{$this->papers['ENG']->public_id}/marks")->assertForbidden();
    $this->put(BRIGHT_SCHOOL."/examinations/{$exam}/papers/{$this->papers['ENG']->public_id}/marks", ['marks' => [$this->ama->id => []]])->assertForbidden();
    $this->get(BRIGHT_SCHOOL."/examinations/{$exam}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('papers', 1)->where('papers.0.subject', 'Mathematics')->where('hiddenPapers', 1)->where('options', null));

    // Results are not published: no readiness check and no student results for a teacher.
    $this->get(BRIGHT_SCHOOL."/examinations/{$exam}/results")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('published', false)->where('readiness', null)->where('sheet', null)->where('history', []));

    // Pages for managing the school's academics are closed to them.
    foreach (['/examinations/create', '/examinations/types', '/timetable/setup', '/promotions', '/staff-attendance', '/academic-reports', '/settings/academics', '/calendar/create'] as $path) {
        $this->get(BRIGHT_SCHOOL.$path)->assertForbidden();
    }

    $this->post(BRIGHT_SCHOOL."/examinations/{$exam}/publish")->assertForbidden();
    $this->post(BRIGHT_SCHOOL.'/teaching-assignments', ['staff_member_id' => $this->yaw->id, 'school_class_id' => $this->other->id])->assertForbidden();

    // Registers: their class is offered; another class cannot be taken.
    $this->get(BRIGHT_SCHOOL.'/attendance')->assertOk()->assertInertia(fn (Assert $page) => $page->has('classes', 1)->where('classes.0.label', 'Basic 7'));
    $this->post(BRIGHT_SCHOOL.'/attendance', ['school_class_id' => $this->other->id, 'date' => '2027-01-14', 'marks' => [$this->ama->id => ['status' => 'present']]])->assertForbidden();

    // Once published, they see their class's results and its published report cards, but never drafts of other classes.
    publishAll($this);
    $card = inSchool($this->bright, fn () => ReportCard::query()->where('student_id', $this->ama->id)->sole());
    $this->get(BRIGHT_SCHOOL."/examinations/{$exam}/results?view=class&class={$this->class->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('published', true)->has('sheet.students', 2));
    $this->get(BRIGHT_SCHOOL."/report-cards/{$card->public_id}")->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.headRemark', false));
    $this->get(BRIGHT_SCHOOL."/examinations/{$exam}/results?view=class&class={$this->other->id}")->assertForbidden();
});

it('previews and applies a promotion through the confirmation step', function () {
    $next = inSchool($this->bright, function () {
        $year = (new AcademicYear)->forceFill(['name' => '2027/2028', 'code' => 'Y2728', 'start_date' => '2027-09-06', 'end_date' => '2028-07-28', 'status' => 'planned']);
        $year->save();

        return $year;
    });
    $this->actingAs($this->manager);

    $preview = $this->get(BRIGHT_SCHOOL."/promotions/preview?from={$this->year->id}&to={$next->id}&class={$this->class->id}")->assertOk();
    $preview->assertInertia(fn (Assert $page) => $page->component('school/promotions/preview')->has('students', 2)->where('students.0.decision', 'promoted'));
    $rows = collect($preview->viewData('page')['props']['students']);

    $this->post(BRIGHT_SCHOOL.'/promotions', [
        'from_academic_year_id' => $this->year->id,
        'to_academic_year_id' => $next->id,
        'school_class_id' => $this->class->id,
        'decisions' => $rows->map(fn ($row) => [
            'enrolment' => $row['enrolment'],
            'decision' => $row['name'] === 'Ama Boateng' ? 'repeated' : 'promoted',
            'school_class_id' => $row['name'] === 'Ama Boateng' ? null : $this->other->id,
        ])->all(),
    ])->assertSessionHasNoErrors()->assertRedirect();

    $batch = inSchool($this->bright, fn () => PromotionBatch::query()->sole());
    expect($batch->promoted_count)->toBe(1)->and($batch->repeated_count)->toBe(1);
    $this->get(BRIGHT_SCHOOL."/promotions/{$batch->public_id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('school/promotions/show')->has('students', 2));

    inSchool($this->bright, function () use ($next) {
        expect(StudentEnrolment::query()->where('academic_year_id', $next->id)->where('student_id', $this->ama->id)->value('school_class_id'))->toBe($this->class->id)
            ->and(StudentEnrolment::query()->where('academic_year_id', $next->id)->where('student_id', $this->kofi->id)->value('school_class_id'))->toBe($this->other->id);
    });

    // A teacher cannot promote.
    $this->actingAs(teacherAccount($this->bright, $this->yaw))->get(BRIGHT_SCHOOL."/promotions/preview?from={$this->year->id}&to={$next->id}")->assertForbidden();
});

it('checks lessons for clashes before saving, and deletes only unused planned years', function () {
    $this->actingAs($this->manager);
    $this->post(BRIGHT_SCHOOL.'/timetable/periods', ['name' => 'Period 1', 'starts_at' => '08:00', 'ends_at' => '09:00'])->assertSessionHasNoErrors();
    $period = inSchool($this->bright, fn () => TimetablePeriod::query()->sole());
    $lesson = ['academic_term_id' => $this->terms[2]->id, 'weekday' => 1, 'timetable_period_id' => $period->id, 'school_class_id' => $this->class->id, 'subject_id' => $this->math->id, 'staff_member_id' => $this->yaw->id];

    $this->postJson(BRIGHT_SCHOOL.'/timetable/lessons/check', $lesson)->assertOk()
        ->assertJson(['errors' => [], 'warnings' => ['Yaw Ofori has no teaching assignment for Mathematics in Basic 7.']]);
    $this->post(BRIGHT_SCHOOL.'/timetable/lessons', $lesson)->assertSessionHasNoErrors();

    // The same teacher in another class at the same time is a clash, shown before saving and refused on save.
    $clash = ['school_class_id' => $this->other->id] + $lesson;
    $this->postJson(BRIGHT_SCHOOL.'/timetable/lessons/check', $clash)->assertOk()
        ->assertJsonPath('errors.staff_member_id', 'Yaw Ofori already teaches Basic 7 (Mathematics) on Monday, Period 1.');
    $this->post(BRIGHT_SCHOOL.'/timetable/lessons', $clash)->assertSessionHasErrors(['staff_member_id' => 'Yaw Ofori already teaches Basic 7 (Mathematics) on Monday, Period 1.']);
    expect(inSchool($this->bright, fn () => TimetableEntry::query()->count()))->toBe(1);

    // A planned year nobody uses can be deleted; the current year cannot.
    $planned = inSchool($this->bright, function () {
        $year = (new AcademicYear)->forceFill(['name' => '2028/2029', 'code' => 'Y2829', 'start_date' => '2028-09-04', 'end_date' => '2029-07-27', 'status' => 'planned']);
        $year->save();

        return $year;
    });
    $this->delete(BRIGHT_SCHOOL."/settings/academic-years/{$this->year->id}")->assertSessionHasErrors('status');
    $this->delete(BRIGHT_SCHOOL."/settings/academic-years/{$planned->id}")->assertRedirect('/school/settings/academic-years');
    expect(inSchool($this->bright, fn () => AcademicYear::query()->whereKey($planned->id)->exists()))->toBeFalse();

    // The academic policy is saved from its settings page.
    $this->put(BRIGHT_SCHOOL.'/settings/academics', ['shared_subject_teaching' => true, 'publish_incomplete_results' => true, 'show_positions' => true, 'promotion_minimum_average' => 40, 'promotion_minimum_attendance' => null])
        ->assertSessionHasNoErrors();
    $this->get(BRIGHT_SCHOOL.'/settings/academics')->assertInertia(fn (Assert $page) => $page->where('values.show_positions', true)->where('values.promotion_minimum_average', 40));
});

it('shows the current year, term, today\'s registers and coming dates on the dashboard', function () {
    inSchool($this->bright, function () {
        app(StudentAttendanceService::class)->record($this->manager, $this->class, null, '2027-01-15', [
            $this->ama->id => ['status' => 'present'], $this->kofi->id => ['status' => 'absent'],
        ]);
        app(CalendarEventService::class)->create($this->manager, ['title' => 'Independence Day', 'event_type' => 'holiday', 'starts_on' => '2027-03-06', 'is_school_closed' => true]);
        app(CalendarEventService::class)->create($this->manager, ['title' => 'Sports day', 'event_type' => 'school_event', 'starts_on' => '2027-01-29']);
    });

    // An administrator who does not run the onboarding wizard sees the dashboard directly.
    $headteacher = schoolManager($this->bright, SchoolRole::AssistantHeadteacher);
    // Today's attendance and the coming dates are deferred props, loaded once the page is shown.
    $this->actingAs($headteacher)->get(BRIGHT_SCHOOL)->assertOk()->assertInertia(fn (Assert $page) => $page->component('school/dashboard')
        ->where('academic.year.name', '2026/2027')
        ->where('academic.term.name', 'Term 2')
        ->missing('attendance')->missing('upcoming')
        ->loadDeferredProps(fn (Assert $deferred) => $deferred
            ->where('attendance.registers', 1)
            ->where('attendance.classes', 2)
            ->where('attendance.present', 1)
            ->where('attendance.absent', 1)
            ->where('upcoming.0.title', 'Sports day')));
});

it('lists only the registers of the streams a teacher teaches', function () {
    $streamed = classAt($this->bright, 'Basic 9', 9, ['A', 'B']);
    [$a, $b] = inSchool($this->bright, fn () => [$streamed->streams()->where('name', 'A')->sole(), $streamed->streams()->where('name', 'B')->sole()]);
    $esi = enrolStudent($this->bright, $this->manager, $streamed, $this->year, 'Esi', 'Mensah', $a);
    $kwesi = enrolStudent($this->bright, $this->manager, $streamed, $this->year, 'Kwesi', 'Owusu', $b);

    // Yaw teaches stream A only; both streams' registers are taken by the manager.
    $sessionB = inSchool($this->bright, function () use ($streamed, $a, $b, $esi, $kwesi) {
        app(TeachingAssignmentService::class)->assign($this->manager, $this->yaw, $streamed, $a);
        $attendance = app(StudentAttendanceService::class);
        $attendance->record($this->manager, $streamed, $a, '2027-01-15', [$esi->id => ['status' => 'present']]);

        return $attendance->record($this->manager, $streamed, $b, '2027-01-15', [$kwesi->id => ['status' => 'absent']]);
    });

    // The manager sees both registers; the teacher sees stream A's only, and cannot open stream B's.
    $this->actingAs($this->manager)->get(BRIGHT_SCHOOL.'/attendance')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('sessions.data', 2));
    $this->actingAs(teacherAccount($this->bright, $this->yaw))->get(BRIGHT_SCHOOL.'/attendance')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('sessions.data', 1)->where('sessions.data.0.class', 'Basic 9 A'));
    $this->get(BRIGHT_SCHOOL."/attendance/{$sessionB->public_id}")->assertForbidden();
});

it('lets an administrator invite a teacher who then enters marks only within their teaching scope', function () {
    Notification::fake();
    $admin = schoolManager($this->bright, SchoolRole::SchoolAdministrator);
    $this->actingAs($admin)->post(BRIGHT_SCHOOL.'/invitations', ['email' => 'yaw.ofori@example.test', 'role_id' => schoolRoleModel($this->bright, SchoolRole::Teacher)->id])
        ->assertRedirect()->assertSessionHasNoErrors();

    $url = null;
    Notification::assertSentOnDemand(SchoolInvitationNotification::class, function (SchoolInvitationNotification $n) use (&$url) {
        $url = $n->url;

        return true;
    });
    $teacher = inSchool($this->bright, fn () => app(InvitationService::class)->accept(Str::afterLast($url, '/'), null, ['name' => 'Yaw Ofori', 'password' => 'a-long-test-password']));
    inSchool($this->bright, fn () => $this->yaw->forceFill(['user_id' => $teacher->id])->save());

    // The administrator assigns the teaching but holds neither academic permission the new teacher received.
    $this->post(BRIGHT_SCHOOL.'/teaching-assignments', ['staff_member_id' => $this->yaw->id, 'school_class_id' => $this->class->id, 'subject_id' => $this->math->id])
        ->assertRedirect()->assertSessionHasNoErrors();
    inSchool($this->bright, function () use ($admin, $teacher) {
        expect($admin->hasPermissionTo(Permission::MarksEnter->value))->toBeFalse()
            ->and($admin->hasPermissionTo(Permission::ReportCardsRemark->value))->toBeFalse()
            ->and($teacher->getRoleNames()->all())->toBe([SchoolRole::Teacher->value])
            ->and($teacher->hasPermissionTo(Permission::MarksEnter->value))->toBeTrue()
            ->and($teacher->hasPermissionTo(Permission::ReportCardsRemark->value))->toBeTrue();
    });

    // The teacher enters marks for the subject they teach, and nowhere else.
    $component = inSchool($this->bright, fn () => AssessmentComponent::query()->where('examination_id', $this->exam->id)->orderBy('id')->value('id'));
    $marks = ['marks' => [$this->ama->id => [$component => ['status' => 'scored', 'score' => 30]]]];
    $exam = $this->exam->public_id;
    $this->actingAs($teacher)->put(BRIGHT_SCHOOL."/examinations/{$exam}/papers/{$this->papers['MATH']->public_id}/marks", $marks)
        ->assertRedirect()->assertSessionHasNoErrors();
    $this->put(BRIGHT_SCHOOL."/examinations/{$exam}/papers/{$this->papers['ENG']->public_id}/marks", $marks)->assertForbidden();
    $this->post(BRIGHT_SCHOOL."/examinations/{$exam}/papers/{$this->papers['ENG']->public_id}/submit")->assertForbidden();

    expect(inSchool($this->bright, fn () => AssessmentMark::query()->pluck('examination_paper_id')->all()))->toBe([$this->papers['MATH']->id]);
});

it('keeps examinations, marks, remarks and publication closed to a school administrator', function () {
    $admin = schoolManager($this->bright, SchoolRole::SchoolAdministrator);
    $exam = $this->exam->public_id;
    $math = $this->papers['MATH']->public_id;
    $this->actingAs($admin);

    // Staff administration is theirs; running examinations and entering or correcting marks are not.
    $this->get(BRIGHT_SCHOOL.'/teaching-assignments')->assertOk();
    $this->get(BRIGHT_SCHOOL."/examinations/{$exam}")->assertOk();
    $this->get(BRIGHT_SCHOOL.'/examinations/create')->assertForbidden();
    $this->get(BRIGHT_SCHOOL."/examinations/{$exam}/papers/{$math}/marks")->assertForbidden();
    $this->put(BRIGHT_SCHOOL."/examinations/{$exam}/papers/{$math}/marks", ['marks' => [$this->ama->id => []]])->assertForbidden();
    $this->post(BRIGHT_SCHOOL."/examinations/{$exam}/papers/{$math}/submit")->assertForbidden();
    $this->post(BRIGHT_SCHOOL."/examinations/{$exam}/papers/{$math}/reopen", ['reason' => 'A correction is needed'])->assertForbidden();
    $this->post(BRIGHT_SCHOOL."/examinations/{$exam}/publish")->assertForbidden();

    // Once results are published they may read them, but draft report cards, remarks and publication stay closed.
    publishAll($this);
    $card = inSchool($this->bright, fn () => ReportCard::query()->where('student_id', $this->ama->id)->sole());
    $this->get(BRIGHT_SCHOOL."/examinations/{$exam}/results")->assertOk()->assertInertia(fn (Assert $page) => $page->where('published', true));
    // A card the user may not see is reported as not found, so its existence is not confirmed. The remark route itself
    // needs report_cards.remark, which the administrator lacks (403).
    $this->get(BRIGHT_SCHOOL."/report-cards/{$card->public_id}")->assertNotFound();
    $this->get(BRIGHT_SCHOOL."/report-cards/{$card->public_id}/pdf")->assertNotFound();
    $this->put(BRIGHT_SCHOOL."/report-cards/{$card->public_id}/remarks", ['class_teacher_remark' => 'A good term'])->assertForbidden();
    $this->post(BRIGHT_SCHOOL."/examinations/{$exam}/report-cards/publish")->assertForbidden();
    $this->post(BRIGHT_SCHOOL."/examinations/{$exam}/withdraw", ['reason' => 'Withdrawing without permission'])->assertForbidden();

    expect(inSchool($this->bright, fn () => [AssessmentMark::query()->where(fn ($q) => $q->where('entered_by', $admin->id)->orWhere('updated_by', $admin->id))->count(), $card->fresh()->status]))
        ->toBe([0, ReportCardStatus::Draft]);
});

it('keeps a stream teacher to their own stream\'s report cards, registers and dashboard figures', function () {
    $streamed = classAt($this->bright, 'Basic 9', 9, ['A', 'B']);
    [$a, $b] = inSchool($this->bright, fn () => [$streamed->streams()->where('name', 'A')->sole(), $streamed->streams()->where('name', 'B')->sole()]);
    subjectFor($this->bright, $this->manager, [$streamed], 'Science', 'SCI');
    $esi = enrolStudent($this->bright, $this->manager, $streamed, $this->year, 'Esi', 'Mensah', $a);
    $kwesi = enrolStudent($this->bright, $this->manager, $streamed, $this->year, 'Kwesi', 'Owusu', $b);

    // Yaw teaches stream A and is its class teacher. Both streams sit the examination and are registered today.
    $sessionB = inSchool($this->bright, function () use ($streamed, $a, $b, $esi, $kwesi) {
        app(TeachingAssignmentService::class)->assign($this->manager, $this->yaw, $streamed, $a);
        $a->forceFill(['class_teacher_id' => $this->yaw->id])->save();
        app(ExaminationScheduleService::class)->generate($this->manager, $this->exam, $streamed);

        $marks = app(MarksService::class);
        $components = AssessmentComponent::query()->where('examination_id', $this->exam->id)->pluck('id');

        foreach (ExaminationPaper::query()->where('examination_id', $this->exam->id)->where('school_class_id', $streamed->id)->get() as $paper) {
            $entries = [];

            foreach ([$esi, $kwesi] as $student) {
                foreach ($components as $component) {
                    $entries[$student->id][$component] = ['status' => 'scored', 'score' => 35];
                }
            }

            $marks->save($this->manager, $paper, $entries);
            $marks->submit($this->manager, $paper);
        }

        $attendance = app(StudentAttendanceService::class);
        $attendance->record($this->manager, $streamed, $a, '2027-01-15', [$esi->id => ['status' => 'present']]);

        return $attendance->record($this->manager, $streamed, $b, '2027-01-15', [$kwesi->id => ['status' => 'absent']]);
    });
    publishAll($this);
    [$cardA, $cardB] = inSchool($this->bright, fn () => [ReportCard::query()->where('student_id', $esi->id)->sole(), ReportCard::query()->where('student_id', $kwesi->id)->sole()]);

    // The Admissions Officer role only opens the dashboard: it adds no academic reach.
    $teacher = teacherAccount($this->bright, $this->yaw);
    inSchool($this->bright, fn () => $teacher->assignRole(schoolRoleModel($this->bright, SchoolRole::AdmissionsOfficer)));
    $exam = $this->exam->public_id;
    $this->actingAs($teacher);

    // Draft cards: the list holds stream A's card only. Stream B's card cannot be opened, downloaded or remarked by its id:
    // it is reported as not found, as another class's card is.
    $this->get(BRIGHT_SCHOOL."/examinations/{$exam}/report-cards")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('cards.data', 1)->where('cards.data.0.id', $cardA->public_id)->where('cards.data.0.class', 'Basic 9 A'));
    $this->get(BRIGHT_SCHOOL."/report-cards/{$cardA->public_id}")->assertOk();
    $this->get(BRIGHT_SCHOOL."/report-cards/{$cardB->public_id}")->assertNotFound();
    $this->get(BRIGHT_SCHOOL."/report-cards/{$cardB->public_id}/pdf")->assertNotFound();
    $this->put(BRIGHT_SCHOOL."/report-cards/{$cardB->public_id}/remarks", ['class_teacher_remark' => 'Not my stream'])->assertNotFound();
    $this->put(BRIGHT_SCHOOL."/report-cards/{$cardA->public_id}/remarks", ['class_teacher_remark' => 'A steady term'])->assertRedirect()->assertSessionHasNoErrors();

    // Published cards: the same.
    inSchool($this->bright, fn () => app(ReportCardService::class)->publish($this->manager, $this->exam->fresh()));
    $this->get(BRIGHT_SCHOOL."/examinations/{$exam}/report-cards?status=published")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->has('cards.data', 1)->where('cards.data.0.id', $cardA->public_id));
    $this->get(BRIGHT_SCHOOL."/report-cards/{$cardA->public_id}/pdf")->assertOk();
    $this->get(BRIGHT_SCHOOL."/report-cards/{$cardB->public_id}")->assertNotFound();
    $this->get(BRIGHT_SCHOOL."/report-cards/{$cardB->public_id}/pdf")->assertNotFound();
    expect(inSchool($this->bright, fn () => [$cardA->fresh()->class_teacher_remark, $cardB->fresh()->class_teacher_remark]))->toBe(['A steady term', null]);

    // Registers and today's dashboard figures: stream A's only.
    $this->get(BRIGHT_SCHOOL.'/attendance')->assertOk()->assertInertia(fn (Assert $page) => $page->has('sessions.data', 1)->where('sessions.data.0.class', 'Basic 9 A'));
    $this->get(BRIGHT_SCHOOL."/attendance/{$sessionB->public_id}")->assertForbidden();
    $this->get(BRIGHT_SCHOOL)->assertOk()->assertInertia(fn (Assert $page) => $page->component('school/dashboard')
        ->loadDeferredProps(fn (Assert $deferred) => $deferred->where('attendance.marked', 1)->where('attendance.present', 1)->where('attendance.absent', 0)));

    // Someone who reaches every class sees both streams.
    $this->actingAs(schoolManager($this->bright, SchoolRole::AssistantHeadteacher))->get(BRIGHT_SCHOOL)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->loadDeferredProps(fn (Assert $deferred) => $deferred->where('attendance.marked', 2)->where('attendance.absent', 1)));
});
