<?php

use App\Enums\Academic\ExaminationStatus;
use App\Enums\Academic\PaperMarksStatus;
use App\Enums\Academic\ReportCardStatus;
use App\Enums\SchoolRole;
use App\Models\Academic\GradingSystem;
use App\Models\Examinations\AssessmentComponent;
use App\Models\Examinations\AssessmentMark;
use App\Models\Examinations\AssessmentMarkRevision;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationPaper;
use App\Models\Examinations\ExaminationResult;
use App\Models\Examinations\ReportCard;
use App\Models\Examinations\ResultPublication;
use App\Services\Academic\GradingService;
use App\Services\Academic\TeachingAssignmentService;
use App\Services\Examinations\ExaminationScheduleService;
use App\Services\Examinations\ExaminationService;
use App\Services\Examinations\GradeResolver;
use App\Services\Examinations\MarksService;
use App\Services\Examinations\ReportCardService;
use App\Services\Examinations\ResultCalculator;
use App\Services\Examinations\ResultPublicationService;
use App\Services\Examinations\ResultsQuery;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $f = academicSchools();
    $this->bright = $f['bright'];
    $this->royal = $f['royal'];
    $this->year = $f['brightYear'];
    $this->terms = $f['brightTerms'];
    $this->manager = schoolManager($this->bright);
    $this->class = classAt($this->bright, 'Basic 7', 7);
    $this->math = subjectFor($this->bright, $this->manager, [$this->class], 'Mathematics', 'MATH');
    $this->english = subjectFor($this->bright, $this->manager, [$this->class], 'English', 'ENG');
    $this->ama = enrolStudent($this->bright, $this->manager, $this->class, $this->year, 'Ama', 'Boateng');
    $this->kofi = enrolStudent($this->bright, $this->manager, $this->class, $this->year, 'Kofi', 'Asante');
    $this->exam = makeExamination($this->bright, $this->manager, $this->terms[2]);
});

/** Schedules both subjects and opens marks entry. */
function openExam($test): array
{
    $papers = inSchool($test->bright, function () use ($test) {
        app(ExaminationScheduleService::class)->generate($test->manager, $test->exam, $test->class);

        return ExaminationPaper::query()->where('examination_id', $test->exam->id)->with('subject')->get()->keyBy(fn ($p) => $p->subject->code);
    });
    inSchool($test->bright, fn () => app(ExaminationService::class)->open($test->manager, $test->exam));

    return [$papers['MATH'], $papers['ENG']];
}

function components($test): array
{
    return inSchool($test->bright, fn () => AssessmentComponent::query()->where('examination_id', $test->exam->id)->orderBy('sort_order')->pluck('id')->all());
}

it('creates examinations inside a term, with components weighted to 100 that change only in draft', function () {
    $service = app(ExaminationService::class);
    $grading = gradingSystem($this->bright, $this->manager, ['name' => 'Second scale']);
    $type = examinationType($this->bright, $this->manager, 'Mid-term');
    $payload = [
        'examination_type_id' => $type->id, 'academic_term_id' => $this->terms[2]->id, 'grading_system_id' => $grading->id,
        'name' => 'Mid-term test', 'starts_on' => '2027-02-15', 'ends_on' => '2027-02-19',
        'components' => [['name' => 'Test', 'max_score' => 50, 'weight' => 100]],
    ];

    expect(fn () => inSchool($this->bright, fn () => $service->create($this->manager, ['components' => [['name' => 'A', 'max_score' => 10, 'weight' => 60]]] + $payload)))
        ->toThrow(ValidationException::class, 'The component weights must add up to 100 (they add up to 60.00).')
        ->and(fn () => inSchool($this->bright, fn () => $service->create($this->manager, ['ends_on' => '2027-04-20'] + $payload)))
        ->toThrow(ValidationException::class, 'The examination must fall within Term 2')
        ->and(fn () => inSchool($this->bright, fn () => $service->create($this->manager, ['academic_term_id' => $this->terms[1]->id, 'starts_on' => '2026-10-01', 'ends_on' => '2026-10-02'] + $payload)))
        ->toThrow(ValidationException::class, 'Term 1 is closed.')
        ->and(fn () => inSchool($this->bright, fn () => $service->create($this->manager, ['name' => 'End of term examination'] + $payload)))
        ->toThrow(ValidationException::class, 'This term already has an examination with this name.');

    // Another school's grading system and term are simply not found.
    $royalGrading = gradingSystem($this->royal, schoolManager($this->royal));
    expect(fn () => inSchool($this->bright, fn () => $service->create($this->manager, ['grading_system_id' => $royalGrading->id] + $payload)))
        ->toThrow(ValidationException::class, 'Choose an active grading system.');

    $exam = inSchool($this->bright, fn () => $service->create($this->manager, $payload));
    expect($exam->status)->toBe(ExaminationStatus::Draft)
        ->and($exam->academic_year_id)->toBe($this->year->id);

    // Components can change in draft...
    inSchool($this->bright, fn () => $service->update($this->manager, $exam, ['components' => [['name' => 'Paper 1', 'max_score' => 50, 'weight' => 50], ['name' => 'Paper 2', 'max_score' => 50, 'weight' => 50]]] + $payload));
    expect(inSchool($this->bright, fn () => AssessmentComponent::query()->where('examination_id', $exam->id)->pluck('name')->all()))->toBe(['Paper 1', 'Paper 2']);

    // ...opening needs a schedule; once open the components are fixed.
    expect(fn () => inSchool($this->bright, fn () => $service->open($this->manager, $exam)))->toThrow(ValidationException::class, 'Schedule at least one paper before opening marks entry.');
    inSchool($this->bright, fn () => app(ExaminationScheduleService::class)->add($this->manager, $exam, ['school_class_id' => $this->class->id, 'subject_id' => $this->math->id]));
    inSchool($this->bright, fn () => $service->open($this->manager, $exam));
    expect(fn () => inSchool($this->bright, fn () => $service->update($this->manager, $exam->fresh(), $payload)))
        ->toThrow(ValidationException::class, 'Marks entry is open. Return the examination to draft to change its type, term, grading system or components.');

    // A teacher cannot manage examinations.
    $teacher = teacherAccount($this->bright, makeTeacher($this->bright, $this->manager));
    expect(fn () => inSchool($this->bright, fn () => $service->create($teacher, ['name' => 'Other'] + $payload)))->toThrow(AuthorizationException::class);
});

it('schedules papers without double-booking a class and only for subjects the class takes', function () {
    $schedule = app(ExaminationScheduleService::class);
    $streamed = classAt($this->bright, 'Basic 8', 8, ['A', 'B']);
    $science = subjectFor($this->bright, $this->manager, [$streamed], 'Science', 'SCI');
    [$a, $b] = inSchool($this->bright, fn () => $streamed->streams()->orderBy('name')->get()->all());
    $paper = fn (array $data) => inSchool($this->bright, fn () => $schedule->add($this->manager, $this->exam, $data));

    $paper(['school_class_id' => $this->class->id, 'subject_id' => $this->math->id, 'paper_date' => '2027-03-22', 'starts_at' => '09:00', 'ends_at' => '11:00']);

    expect(fn () => $paper(['school_class_id' => $this->class->id, 'subject_id' => $this->math->id]))
        ->toThrow(ValidationException::class, 'Mathematics is already scheduled for Basic 7 in this examination.')
        ->and(fn () => $paper(['school_class_id' => $this->class->id, 'subject_id' => $this->english->id, 'paper_date' => '2027-03-22', 'starts_at' => '10:30', 'ends_at' => '12:00']))
        ->toThrow(ValidationException::class, 'Basic 7 already sits Mathematics from 09:00 to 11:00 on Mon 22 Mar. Choose another time.')
        ->and(fn () => $paper(['school_class_id' => $this->class->id, 'subject_id' => $science->id]))
        ->toThrow(ValidationException::class, 'Science is not taught in Basic 7.')
        ->and(fn () => $paper(['school_class_id' => $this->class->id, 'subject_id' => $this->english->id, 'paper_date' => '2027-04-05']))
        ->toThrow(ValidationException::class, 'Choose a date within the examination');

    // Back to back is fine.
    $paper(['school_class_id' => $this->class->id, 'subject_id' => $this->english->id, 'paper_date' => '2027-03-22', 'starts_at' => '11:00', 'ends_at' => '12:00']);

    // A whole-class paper covers every stream; stream papers of different streams do not clash.
    $paper(['school_class_id' => $streamed->id, 'class_stream_id' => $a->id, 'subject_id' => $science->id, 'paper_date' => '2027-03-23', 'starts_at' => '09:00', 'ends_at' => '10:00']);
    $paper(['school_class_id' => $streamed->id, 'class_stream_id' => $b->id, 'subject_id' => $science->id, 'paper_date' => '2027-03-23', 'starts_at' => '09:00', 'ends_at' => '10:00']);
    expect(fn () => $paper(['school_class_id' => $streamed->id, 'subject_id' => $science->id]))
        ->toThrow(ValidationException::class, 'Science is already scheduled for Basic 8 A in this examination.');

    // Another school's teacher cannot be the marks teacher.
    $royalTeacher = makeTeacher($this->royal, schoolManager($this->royal));
    expect(fn () => inSchool($this->bright, fn () => $schedule->update($this->manager, ExaminationPaper::query()->where('subject_id', $this->english->id)->sole(), [
        'school_class_id' => $this->class->id, 'subject_id' => $this->english->id, 'marks_teacher_id' => $royalTeacher->id,
    ])))->toThrow(ValidationException::class, 'Choose an active teacher of this school.');
});

it('enters marks within the maximum for the paper\'s own teacher only, keeping every change', function () {
    [$math, $english] = openExam($this);
    [$ca, $exam] = components($this);
    $teacher = makeTeacher($this->bright, $this->manager, 'Yaw', 'Mensah');
    $other = makeTeacher($this->bright, $this->manager, 'Akua', 'Darko');
    $teacherUser = teacherAccount($this->bright, $teacher);
    $otherUser = teacherAccount($this->bright, $other);
    inSchool($this->bright, fn () => app(TeachingAssignmentService::class)->assign($this->manager, $teacher, $this->class, null, $this->math));
    $marks = app(MarksService::class);

    // The math teacher may enter Mathematics, not English; another teacher neither.
    expect(fn () => inSchool($this->bright, fn () => $marks->save($otherUser, $math, [$this->ama->id => [$ca => ['score' => 30]]])))->toThrow(AuthorizationException::class)
        ->and(fn () => inSchool($this->bright, fn () => $marks->save($teacherUser, $english, [$this->ama->id => [$ca => ['score' => 30]]])))->toThrow(AuthorizationException::class)
        ->and(fn () => inSchool($this->bright, fn () => $marks->save($teacherUser, $math, [$this->ama->id => [$ca => ['score' => 41]]])))->toThrow(ValidationException::class, 'Class work must be between 0 and 40.')
        ->and(fn () => inSchool($this->bright, fn () => $marks->save($teacherUser, $math, [$this->ama->id => [$ca => ['score' => '12.345']]])))->toThrow(ValidationException::class, 'use at most two decimal places');

    // A student of another class is not on the sheet.
    $elsewhere = enrolStudent($this->bright, $this->manager, classAt($this->bright, 'Basic 9', 9), $this->year, 'Esi', 'Owusu');
    expect(fn () => inSchool($this->bright, fn () => $marks->save($teacherUser, $math, [$elsewhere->id => [$ca => ['score' => 10]]])))
        ->toThrow(ValidationException::class, 'This student does not sit this paper.');

    $saved = inSchool($this->bright, fn () => $marks->save($teacherUser, $math, [
        $this->ama->id => [$ca => ['score' => '36'], $exam => ['score' => '81.5']],
        $this->kofi->id => [$ca => ['status' => 'absent']],
    ]));
    expect($saved)->toBe(['created' => 3, 'changed' => 0]);

    // Submitting needs every mark; the missing one is reported.
    expect(fn () => inSchool($this->bright, fn () => $marks->submit($teacherUser, $math)))->toThrow(ValidationException::class, '1 mark still missing.');

    // A change before submission is kept as a revision; blanking an entered mark is refused.
    inSchool($this->bright, fn () => $marks->save($teacherUser, $math, [$this->ama->id => [$exam => ['score' => '82']]]));
    expect(fn () => inSchool($this->bright, fn () => $marks->save($teacherUser, $math, [$this->ama->id => [$exam => ['score' => '']]])))
        ->toThrow(ValidationException::class, 'Ama Boateng: the Examination mark cannot be cleared. Mark the student absent or exempt instead.');
    inSchool($this->bright, fn () => $marks->save($teacherUser, $math, [$this->kofi->id => [$exam => ['score' => '55']]]));
    inSchool($this->bright, fn () => $marks->submit($teacherUser, $math));

    $revision = inSchool($this->bright, fn () => AssessmentMarkRevision::query()->sole());
    expect([(string) $revision->old_score, (string) $revision->new_score, $revision->changed_by])->toBe(['81.50', '82.00', $teacherUser->id]);

    // Submitted marks need marks.correct (not held by teachers) and a reason.
    expect(fn () => inSchool($this->bright, fn () => $marks->save($teacherUser, $math, [$this->ama->id => [$exam => ['score' => '90']]], 'Typo fixed')))
        ->toThrow(AuthorizationException::class, 'These marks have been submitted.');
    $officer = schoolManager($this->bright, SchoolRole::ExaminationOfficer);
    expect(fn () => inSchool($this->bright, fn () => $marks->save($officer, $math, [$this->ama->id => [$exam => ['score' => '90']]])))
        ->toThrow(ValidationException::class, 'Give a reason for correcting submitted marks');
    inSchool($this->bright, fn () => $marks->save($officer, $math, [$this->ama->id => [$exam => ['score' => '90']]], 'Script re-marked'));

    expect(inSchool($this->bright, fn () => AssessmentMarkRevision::query()->latest('id')->first()->reason))->toBe('Script re-marked')
        ->and(inSchool($this->bright, fn () => $math->fresh()->marks_status))->toBe(PaperMarksStatus::Submitted);
});

it('calculates weighted results, handling absence, exemption and missing marks with exact decimals', function () {
    $calculator = app(ResultCalculator::class);
    $components = inSchool($this->bright, fn () => AssessmentComponent::query()->where('examination_id', $this->exam->id)->orderBy('sort_order')->get());
    [$ca, $exam] = $components->modelKeys();
    $grades = inSchool($this->bright, fn () => GradeResolver::forSystem($this->exam->grading_system_id));
    $mark = fn (string $status, ?string $score) => (new AssessmentMark)->forceFill(['status' => $status, 'score' => $score]);
    $score = fn (array $marks) => $calculator->score($components, collect($marks), $grades);

    // 33/40 x 40 + 67.5/100 x 60 = 33 + 40.5 = 73.5 -> B2.
    expect($score([$ca => $mark('scored', '33'), $exam => $mark('scored', '67.5')]))
        ->toMatchArray(['score' => '73.50', 'complete' => true, 'ungraded' => false])
        ->and($score([$ca => $mark('scored', '33'), $exam => $mark('scored', '67.5')])['grade']['code'])->toBe('B2');

    // Absent counts as zero: 0 + 50/100 x 60 = 30.
    expect($score([$ca => $mark('absent', null), $exam => $mark('scored', '50')])['score'])->toBe('30.00');

    // Exempt from class work: the examination alone scales to 100.
    expect($score([$ca => $mark('exempt', null), $exam => $mark('scored', '71.25')])['score'])->toBe('71.25');

    // Exempt from everything: no score, no grade, still complete.
    expect($score([$ca => $mark('exempt', null), $exam => $mark('exempt', null)]))->toMatchArray(['score' => null, 'exempt' => true, 'complete' => true]);

    // A missing mark makes the result incomplete.
    expect($score([$ca => $mark('scored', '40')]))->toMatchArray(['score' => null, 'complete' => false, 'missing' => 1]);

    // Rounding half up at two decimals: 1/3 of 40 = 13.333.. + 60 = 73.33.
    $third = collect([(new AssessmentComponent)->forceFill(['id' => 1, 'name' => 'A', 'max_score' => '3', 'weight' => '40']), (new AssessmentComponent)->forceFill(['id' => 2, 'name' => 'B', 'max_score' => '100', 'weight' => '60'])]);
    expect($calculator->score($third, collect([1 => $mark('scored', '1'), 2 => $mark('scored', '100')]), $grades)['score'])->toBe('73.33');

    expect(ResultCalculator::positions([1 => '80.00', 2 => '75.50', 3 => '80.00', 4 => null, 5 => '60.00']))->toBe([1 => 1, 3 => 1, 2 => 3, 5 => 4]);
});

it('publishes complete results with grades from the school\'s own scale and refuses incomplete ones unless policy allows', function () {
    [$math, $english] = openExam($this);
    [$ca, $exam] = components($this);
    $marks = app(MarksService::class);
    $publisher = app(ResultPublicationService::class);

    inSchool($this->bright, fn () => $marks->save($this->manager, $math, [
        $this->ama->id => [$ca => ['score' => 36], $exam => ['score' => 90]],
        $this->kofi->id => [$ca => ['score' => 20], $exam => ['score' => 45]],
    ]));
    inSchool($this->bright, fn () => $marks->submit($this->manager, $math));
    inSchool($this->bright, fn () => $marks->save($this->manager, $english, [$this->ama->id => [$ca => ['score' => 30], $exam => ['score' => 70]]]));

    // Incomplete: one paper pending and Kofi has no English marks.
    expect(fn () => inSchool($this->bright, fn () => $publisher->publish($this->manager, $this->exam)))
        ->toThrow(ValidationException::class, "Results are incomplete: 1 paper not submitted and 1 result missing marks. The school's academic policy does not allow publishing incomplete results.");

    // Teachers cannot publish, nor see unpublished results.
    $teacher = teacherAccount($this->bright, makeTeacher($this->bright, $this->manager));
    expect(fn () => inSchool($this->bright, fn () => $publisher->publish($teacher, $this->exam)))->toThrow(AuthorizationException::class)
        ->and(fn () => inSchool($this->bright, fn () => $publisher->readiness($teacher, $this->exam)))->toThrow(AuthorizationException::class);

    // With the policy, an override needs a reason and is recorded.
    academicSettings($this->bright, $this->manager, 'academics', ['publish_incomplete_results' => true]);
    expect(fn () => inSchool($this->bright, fn () => $publisher->publish($this->manager, $this->exam, 'short')))
        ->toThrow(ValidationException::class, 'Give a reason (at least 10 characters) to publish them anyway.');
    $publication = inSchool($this->bright, fn () => $publisher->publish($this->manager, $this->exam, 'Kofi was ill during English; reports due today.'));

    expect($publication->incomplete)->toBeTrue()
        ->and($publication->override_reason)->toBe('Kofi was ill during English; reports due today.')
        ->and(inSchool($this->bright, fn () => $this->exam->fresh()->status))->toBe(ExaminationStatus::Published);

    $results = inSchool($this->bright, fn () => ExaminationResult::query()->where('result_publication_id', $publication->id)->get()->keyBy(fn ($r) => $r->student_id.'-'.$r->subject_id));
    // Ama maths: 36/40x40 + 90/100x60 = 36 + 54 = 90 -> A1; Kofi maths: 20 + 27 = 47 -> F9 (fail).
    expect([(string) $results[$this->ama->id.'-'.$this->math->id]->score, $results[$this->ama->id.'-'.$this->math->id]->grade_code, $results[$this->ama->id.'-'.$this->math->id]->subject_position])->toBe(['90.00', 'A1', 1])
        ->and([(string) $results[$this->kofi->id.'-'.$this->math->id]->score, $results[$this->kofi->id.'-'.$this->math->id]->grade_code, $results[$this->kofi->id.'-'.$this->math->id]->is_pass])->toBe(['47.00', 'F9', false])
        ->and([$results[$this->kofi->id.'-'.$this->english->id]->complete, $results[$this->kofi->id.'-'.$this->english->id]->score])->toBe([false, null]);

    // Published marks cannot change; a draft report card exists per student.
    expect(fn () => inSchool($this->bright, fn () => $marks->save($this->manager, $english, [$this->kofi->id => [$ca => ['score' => 10]]])))
        ->toThrow(ValidationException::class, 'Results of this examination are published.')
        ->and(inSchool($this->bright, fn () => ReportCard::query()->where('status', 'draft')->count()))->toBe(2);
});

it('refuses to publish scores that the grading scale does not cover', function () {
    $grading = gradingSystem($this->bright, $this->manager, ['name' => 'Gappy', 'bands' => [
        ['code' => 'P', 'description' => null, 'min_score' => '50', 'max_score' => '100', 'remark' => 'Pass', 'is_pass' => true],
        ['code' => 'F', 'description' => null, 'min_score' => '0', 'max_score' => '40', 'remark' => 'Fail', 'is_pass' => false],
    ]]);
    $this->exam = makeExamination($this->bright, $this->manager, $this->terms[2], $grading, ['name' => 'Gappy test']);
    [$math, $english] = openExam($this);
    [$ca, $exam] = components($this);
    $marks = app(MarksService::class);

    foreach ([$math, $english] as $paper) {
        inSchool($this->bright, fn () => $marks->save($this->manager, $paper, [
            $this->ama->id => [$ca => ['score' => 18], $exam => ['score' => 45]],
            $this->kofi->id => [$ca => ['score' => 40], $exam => ['score' => 100]],
        ]));
        inSchool($this->bright, fn () => $marks->submit($this->manager, $paper));
    }

    // 18 + 27 = 45: between the bands.
    expect(fn () => inSchool($this->bright, fn () => app(ResultPublicationService::class)->publish($this->manager, $this->exam)))
        ->toThrow(ValidationException::class, '2 scores (for example 45.00) are not covered by any grade of the grading system. Fix the grade ranges first.');
});

it('keeps published report cards frozen, withdraws them with the results and carries remarks to the next version', function () {
    [$math, $english] = openExam($this);
    [$ca, $exam] = components($this);
    $marks = app(MarksService::class);
    $classTeacher = makeTeacher($this->bright, $this->manager, 'Efua', 'Mensah');
    $mathTeacher = makeTeacher($this->bright, $this->manager, 'Yaw', 'Ofori');
    inSchool($this->bright, fn () => $this->class->forceFill(['class_teacher_id' => $classTeacher->id])->save());
    inSchool($this->bright, fn () => app(TeachingAssignmentService::class)->assign($this->manager, $mathTeacher, $this->class, null, $this->math));
    $classTeacherUser = teacherAccount($this->bright, $classTeacher, SchoolRole::ClassTeacher);
    $mathTeacherUser = teacherAccount($this->bright, $mathTeacher, SchoolRole::SubjectTeacher);

    foreach ([$math, $english] as $paper) {
        inSchool($this->bright, fn () => $marks->save($this->manager, $paper, [
            $this->ama->id => [$ca => ['score' => 36], $exam => ['score' => 90]],
            $this->kofi->id => [$ca => ['score' => 30], $exam => ['score' => 60]],
        ]));
        inSchool($this->bright, fn () => $marks->submit($this->manager, $paper));
    }

    inSchool($this->bright, fn () => app(ResultPublicationService::class)->publish($this->manager, $this->exam));
    $cards = app(ReportCardService::class);
    $card = inSchool($this->bright, fn () => ReportCard::query()->where('student_id', $this->ama->id)->sole());

    // Remarks: the class teacher, the subject teacher for their subject only, the head.
    inSchool($this->bright, fn () => $cards->remark($classTeacherUser, $card, ['class_teacher_remark' => 'A diligent pupil.']));
    inSchool($this->bright, fn () => $cards->remark($mathTeacherUser, $card, ['subject_remarks' => [$this->math->id => 'Excellent problem solving.']]));
    expect(fn () => inSchool($this->bright, fn () => $cards->remark($mathTeacherUser, $card, ['subject_remarks' => [$this->english->id => 'Good']])))->toThrow(AuthorizationException::class)
        ->and(fn () => inSchool($this->bright, fn () => $cards->remark($mathTeacherUser, $card, ['class_teacher_remark' => 'Nope'])))->toThrow(AuthorizationException::class)
        ->and(fn () => inSchool($this->bright, fn () => $cards->remark($classTeacherUser, $card, ['head_remark' => 'Nope'])))->toThrow(AuthorizationException::class);
    inSchool($this->bright, fn () => $cards->remark($this->manager, $card, ['head_remark' => 'Keep it up.']));

    // A teacher cannot publish cards; a draft is not visible to a teacher who does not teach the class.
    $stranger = teacherAccount($this->bright, makeTeacher($this->bright, $this->manager, 'Kojo', 'Addo'));
    expect(fn () => inSchool($this->bright, fn () => $cards->publish($classTeacherUser, $this->exam)))->toThrow(AuthorizationException::class)
        ->and(inSchool($this->bright, fn () => $cards->canView($stranger, $card->fresh())))->toBeFalse()
        ->and(inSchool($this->bright, fn () => $cards->canView($classTeacherUser, $card->fresh())))->toBeTrue();

    expect(inSchool($this->bright, fn () => $cards->publish($this->manager, $this->exam)))->toBe(2);
    $published = inSchool($this->bright, fn () => $card->fresh());
    $snapshot = $published->snapshot;

    expect($published->status)->toBe(ReportCardStatus::Published)
        ->and($snapshot['school']['name'])->toBe('Bright Future Academy')
        ->and($snapshot['student']['name'])->toBe('Ama Boateng')
        ->and($snapshot['summary']['average'])->toBe('90.00')
        ->and($snapshot['remarks'])->toMatchArray(['classTeacher' => 'A diligent pupil.', 'head' => 'Keep it up.'])
        ->and(collect($snapshot['subjects'])->firstWhere('subject', 'Mathematics')['teacherRemark'])->toBe('Excellent problem solving.')
        ->and(collect($snapshot['gradingKey'])->pluck('code')->all())->toBe(['A1', 'B2', 'C4', 'F9'])
        // Positions are hidden unless the school shows them.
        ->and($snapshot['summary']['position'])->toBeNull();

    // Editing the grading scale later does not change what was published.
    inSchool($this->bright, fn () => app(GradingService::class)->update($this->manager, GradingSystem::query()->findOrFail($this->exam->grading_system_id), gradingPayload(['bands' => [
        ['code' => 'X', 'description' => null, 'min_score' => '0', 'max_score' => '100', 'remark' => 'Any', 'is_pass' => true],
    ]])));
    expect(app(ReportCardService::class)->content(inSchool($this->bright, fn () => $card->fresh()))['subjects'][0]['grade'])->toBe('A1');

    // Withdrawing the results withdraws the cards; republishing starts version 2 with the remarks carried over.
    $publisher = app(ResultPublicationService::class);
    expect(fn () => inSchool($this->bright, fn () => $publisher->withdraw($this->manager, $this->exam, 'short')))->toThrow(ValidationException::class);
    inSchool($this->bright, fn () => $publisher->withdraw($this->manager, $this->exam, 'English marks were entered for the wrong class.'));

    expect(inSchool($this->bright, fn () => $card->fresh()->status))->toBe(ReportCardStatus::Withdrawn)
        ->and(inSchool($this->bright, fn () => $this->exam->fresh()->status))->toBe(ExaminationStatus::Open)
        ->and(inSchool($this->bright, fn () => app(ResultsQuery::class)->publication($this->exam)))->toBeNull();

    inSchool($this->bright, fn () => $publisher->publish($this->manager, $this->exam));
    $second = inSchool($this->bright, fn () => ReportCard::query()->where('student_id', $this->ama->id)->where('version', 2)->sole());

    expect($second->status)->toBe(ReportCardStatus::Draft)
        ->and($second->class_teacher_remark)->toBe('A diligent pupil.')
        ->and(inSchool($this->bright, fn () => ResultPublication::query()->where('examination_id', $this->exam->id)->count()))->toBe(2)
        ->and(inSchool($this->bright, fn () => ReportCard::query()->where('student_id', $this->ama->id)->count()))->toBe(2);
});

it('shows published results only, and only for the classes a teacher teaches', function () {
    [$math, $english] = openExam($this);
    [$ca, $exam] = components($this);
    $marks = app(MarksService::class);
    $query = app(ResultsQuery::class);
    $other = classAt($this->bright, 'Basic 8', 8);
    $teacher = makeTeacher($this->bright, $this->manager);
    $teacherUser = teacherAccount($this->bright, $teacher);
    inSchool($this->bright, fn () => app(TeachingAssignmentService::class)->assign($this->manager, $teacher, $this->class, null, $this->math));

    foreach ([$math, $english] as $paper) {
        inSchool($this->bright, fn () => $marks->save($this->manager, $paper, [
            $this->ama->id => [$ca => ['score' => 40], $exam => ['score' => 80]],
            $this->kofi->id => [$ca => ['score' => 20], $exam => ['score' => 40]],
        ]));
        inSchool($this->bright, fn () => $marks->submit($this->manager, $paper));
    }

    // Nothing to see before publication.
    expect(inSchool($this->bright, fn () => $query->classSheet($this->manager, $this->exam, $this->class)))->toBeNull();

    inSchool($this->bright, fn () => app(ResultPublicationService::class)->publish($this->manager, $this->exam));
    $sheet = inSchool($this->bright, fn () => $query->classSheet($teacherUser, $this->exam->fresh(), $this->class));

    expect(collect($sheet['students'])->pluck('name', 'position')->all())->toBe([1 => 'Ama Boateng', 2 => 'Kofi Asante'])
        ->and($sheet['students'][0]['average'])->toBe('88.00')
        ->and($sheet['stats']['passRate'])->toEqual(50.0);

    expect(fn () => inSchool($this->bright, fn () => $query->classSheet($teacherUser, $this->exam->fresh(), $other)))->toThrow(AuthorizationException::class)
        ->and(inSchool($this->bright, fn () => $query->student($teacherUser, $this->ama)))->toHaveCount(1);
});
