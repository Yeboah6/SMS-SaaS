<?php

use App\Enums\People\EnrolmentStatus;
use App\Enums\People\StudentStatus;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\PromotionBatch;
use App\Models\Academic\StudentPromotion;
use App\Models\People\StudentClassAssignment;
use App\Models\People\StudentEnrolment;
use App\Services\Academic\PromotionService;
use App\Services\Students\StudentStatusService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $f = academicSchools(capacity: 5);
    $this->bright = $f['bright'];
    $this->royal = $f['royal'];
    $this->from = $f['brightYear'];
    $this->manager = schoolManager($this->bright);
    $this->b5 = classAt($this->bright, 'Basic 5', 5);
    $this->b6 = classAt($this->bright, 'Basic 6', 6, ['Gold', 'Blue']);
    $this->ama = enrolStudent($this->bright, $this->manager, $this->b5, $this->from, 'Ama', 'Boateng');
    $this->kofi = enrolStudent($this->bright, $this->manager, $this->b5, $this->from, 'Kofi', 'Asante');
    $this->gold = inSchool($this->bright, fn () => $this->b6->streams()->where('name', 'Gold')->sole());
    $this->esi = enrolStudent($this->bright, $this->manager, $this->b6, $this->from, 'Esi', 'Owusu', $this->gold);
    $this->to = inSchool($this->bright, function () {
        $year = (new AcademicYear)->forceFill(['name' => '2027/2028', 'code' => 'Y2728', 'start_date' => '2027-09-06', 'end_date' => '2028-07-28', 'status' => 'planned']);
        $year->save();

        return $year;
    });
    $this->service = app(PromotionService::class);
});

function enrolmentOf($test, $student): StudentEnrolment
{
    return inSchool($test->bright, fn () => StudentEnrolment::query()->where('student_id', $student->id)->where('academic_year_id', $test->from->id)->sole());
}

it('previews every active student with the next class by level, graduating the final class', function () {
    $preview = inSchool($this->bright, fn () => $this->service->preview($this->manager, $this->from, $this->to));
    $rows = collect($preview['students'])->keyBy('name');

    expect($rows['Ama Boateng'])->toMatchArray(['decision' => 'promoted', 'targetClassId' => $this->b6->id, 'targetStreamId' => null, 'eligible' => true])
        ->and($rows['Esi Owusu'])->toMatchArray(['decision' => 'graduated', 'targetClassId' => null]);

    // Suspended students and those below the school's minimum attendance are left out for a decision.
    inSchool($this->bright, fn () => app(StudentStatusService::class)->change($this->manager, $this->kofi, StudentStatus::Suspended, 'Discipline'));
    $flagged = collect(inSchool($this->bright, fn () => $this->service->preview($this->manager, $this->from, $this->to))['students'])->firstWhere('name', 'Kofi Asante');
    expect($flagged)->toMatchArray(['decision' => 'excluded', 'flags' => ['Suspended']]);

    // A promotion cannot go backwards or into the same year.
    expect(fn () => inSchool($this->bright, fn () => $this->service->preview($this->manager, $this->to, $this->from)))->toThrow(ValidationException::class, '2026/2027 must come after 2027/2028.')
        ->and(fn () => inSchool($this->bright, fn () => $this->service->preview($this->manager, $this->from, $this->from)))->toThrow(ValidationException::class);

    // Teachers cannot promote.
    $teacher = teacherAccount($this->bright, makeTeacher($this->bright, $this->manager));
    expect(fn () => inSchool($this->bright, fn () => $this->service->preview($teacher, $this->from, $this->to)))->toThrow(AuthorizationException::class);
});

it('promotes, repeats and graduates in one batch, keeping history and capacity unchanged', function () {
    $batch = inSchool($this->bright, fn () => $this->service->promote($this->manager, [
        'from_academic_year_id' => $this->from->id,
        'to_academic_year_id' => $this->to->id,
        'notes' => 'End of year',
        'decisions' => [
            ['enrolment' => enrolmentOf($this, $this->ama)->public_id, 'decision' => 'promoted', 'school_class_id' => $this->b6->id, 'class_stream_id' => $this->gold->id],
            ['enrolment' => enrolmentOf($this, $this->kofi)->public_id, 'decision' => 'repeated', 'reason' => 'Missed most of the year'],
            ['enrolment' => enrolmentOf($this, $this->esi)->public_id, 'decision' => 'graduated'],
        ],
    ]));

    expect([$batch->promoted_count, $batch->repeated_count, $batch->graduated_count, $batch->excluded_count])->toBe([1, 1, 1, 0]);

    $old = enrolmentOf($this, $this->ama);
    $new = inSchool($this->bright, fn () => StudentEnrolment::query()->where('student_id', $this->ama->id)->where('academic_year_id', $this->to->id)->sole());

    // The old enrolment is completed and kept; the new one starts with the new year.
    expect([$old->status, $old->ended_on->toDateString()])->toBe([EnrolmentStatus::Completed, '2027-01-15'])
        ->and([$new->status, $new->school_class_id, $new->class_stream_id, $new->enrolled_on->toDateString()])->toBe([EnrolmentStatus::Active, $this->b6->id, $this->gold->id, '2027-09-06'])
        ->and(inSchool($this->bright, fn () => StudentClassAssignment::query()->where('student_enrolment_id', $old->id)->whereNull('effective_to')->exists()))->toBeFalse();

    $kofi = inSchool($this->bright, fn () => StudentEnrolment::query()->where('student_id', $this->kofi->id)->where('academic_year_id', $this->to->id)->sole());
    expect($kofi->school_class_id)->toBe($this->b5->id)
        ->and(inSchool($this->bright, fn () => $this->esi->fresh()->status))->toBe(StudentStatus::Graduated)
        ->and(inSchool($this->bright, fn () => StudentPromotion::query()->where('student_id', $this->kofi->id)->sole()->reason))->toBe('Missed most of the year')
        // Two students are still active (promotion keeps places); the graduate freed one.
        ->and(inSchool($this->bright, fn () => StudentEnrolment::query()->active()->count()))->toBe(2);

    // The same enrolment cannot be promoted twice.
    expect(fn () => inSchool($this->bright, fn () => $this->service->promote($this->manager, [
        'from_academic_year_id' => $this->from->id, 'to_academic_year_id' => $this->to->id,
        'decisions' => [['enrolment' => $old->public_id, 'decision' => 'promoted', 'school_class_id' => $this->b6->id]],
    ])))->toThrow(ValidationException::class, 'This student is no longer enrolled in 2026/2027.');
});

it('saves nothing when any student in the batch cannot be moved, and reports every problem', function () {
    inSchool($this->bright, fn () => $this->b6->forceFill(['capacity' => 1])->save());
    inSchool($this->bright, fn () => $this->gold->forceFill(['capacity' => null])->save());
    $other = enrolStudent($this->bright, $this->manager, classAt($this->bright, 'Basic 2', 2), $this->from, 'Yaw', 'Mensah');

    try {
        inSchool($this->bright, fn () => $this->service->promote($this->manager, [
            'from_academic_year_id' => $this->from->id,
            'to_academic_year_id' => $this->to->id,
            'decisions' => [
                // The first student fits; the second finds Basic 6 full; the third has no stream chosen.
                ['enrolment' => enrolmentOf($this, $this->ama)->public_id, 'decision' => 'promoted', 'school_class_id' => $this->b6->id, 'class_stream_id' => $this->gold->id],
                ['enrolment' => enrolmentOf($this, $this->kofi)->public_id, 'decision' => 'promoted', 'school_class_id' => $this->b6->id, 'class_stream_id' => $this->gold->id],
                ['enrolment' => enrolmentOf($this, $other)->public_id, 'decision' => 'promoted', 'school_class_id' => $this->b6->id],
                ['enrolment' => enrolmentOf($this, $this->esi)->public_id, 'decision' => 'excluded', 'reason' => 'Awaiting results'],
            ],
        ]));
        $this->fail('The promotion should have failed.');
    } catch (ValidationException $e) {
        expect($e->errors())->toHaveKeys(['decisions.1.decision', 'decisions.2.decision'])->not->toHaveKey('decisions.0.decision')
            ->and($e->errors()['decisions.1.decision'][0])->toBe('Kofi Asante: Basic 6 is full (1 students).')
            ->and($e->errors()['decisions.2.decision'][0])->toBe('Yaw Mensah: Choose a stream: this class is divided into streams.');
    }

    expect(inSchool($this->bright, fn () => [PromotionBatch::query()->count(), StudentPromotion::query()->count(), StudentEnrolment::query()->where('academic_year_id', $this->to->id)->count()]))->toBe([0, 0, 0])
        ->and(enrolmentOf($this, $this->ama)->status)->toBe(EnrolmentStatus::Active);
});

it('only promotes enrolments of the school into its own classes', function () {
    $royalManager = schoolManager($this->royal);

    // Another school sees nothing of these enrolments.
    expect(fn () => inSchool($this->royal, fn () => $this->service->promote($royalManager, [
        'from_academic_year_id' => $this->from->id, 'to_academic_year_id' => $this->to->id,
        'decisions' => [['enrolment' => enrolmentOf($this, $this->ama)->public_id, 'decision' => 'promoted', 'school_class_id' => $this->b6->id]],
    ])))->toThrow(ValidationException::class, 'Choose academic years of this school.');

    // A class of another school is not a valid target.
    $royalClass = classAt($this->royal, 'Basic 6', 6);
    expect(fn () => inSchool($this->bright, fn () => $this->service->promote($this->manager, [
        'from_academic_year_id' => $this->from->id, 'to_academic_year_id' => $this->to->id,
        'decisions' => [['enrolment' => enrolmentOf($this, $this->ama)->public_id, 'decision' => 'promoted', 'school_class_id' => $royalClass->id]],
    ])))->toThrow(ValidationException::class, 'Ama Boateng: Choose the class to promote to.');
});
