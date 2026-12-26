<?php

use App\Enums\SchoolRole;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Models\Examinations\AssessmentComponent;
use App\Models\Examinations\Examination;
use App\Models\Examinations\ExaminationPaper;
use App\Models\People\Guardian;
use App\Models\People\Student;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Examinations\ExaminationScheduleService;
use App\Services\Examinations\ExaminationService;
use App\Services\Examinations\MarksService;
use App\Services\People\GuardianService;
use App\Services\Students\EnrolmentService;

/*
 * Portals and communication fixtures (Phase 12). Records are created through the real services; portal accounts are
 * linked the way an accepted portal invitation links them (the invitation flow itself is tested separately).
 */

const BRIGHT_PORTAL = 'http://brightfuture.platform.test/portal';
const ROYAL_PORTAL = 'http://royalacademy.platform.test/portal';

/**
 * The finance fixture (Bright Future: Ama in Basic 1 A, Kofi in Basic 1 B, Yaw in Basic 2; Royal Academy: Esi) plus:
 * Akosua, the guardian of Ama and Yaw (receives academic and financial messages), with a parent account; Kwame, the
 * guardian of Kofi, with a parent account; and Esi's guardian at Royal Academy, without an account.
 *
 * @return array<string, mixed>
 */
function portalSchools(): array
{
    $f = financeSchools();
    $f['akosua'] = guardianOf($f['bright'], $f['owner'], [$f['ama'], $f['yaw']], ['first_name' => 'Akosua', 'last_name' => 'Mensah', 'phone' => '0241000001', 'email' => 'akosua@example.test']);
    $f['kwame'] = guardianOf($f['bright'], $f['owner'], [$f['kofi']], ['first_name' => 'Kwame', 'last_name' => 'Asante', 'phone' => '0241000002', 'email' => 'kwame@example.test']);
    $f['parentA'] = parentAccount($f['bright'], $f['akosua']);
    $f['parentB'] = parentAccount($f['bright'], $f['kwame']);

    return $f;
}

/**
 * A guardian linked to the given students (academic and financial messages on).
 *
 * @param  array<int, Student>  $students
 * @param  array<string, mixed>  $data
 */
function guardianOf(School $school, User $actor, array $students, array $data = [], array $link = []): Guardian
{
    return inSchool($school, function () use ($actor, $students, $data, $link) {
        $service = app(GuardianService::class);
        $guardian = $service->create($actor, $data + ['first_name' => 'Abena', 'last_name' => 'Owusu', 'phone' => '0201112222']);

        foreach ($students as $student) {
            $service->link($actor, $student, $guardian, $link + ['relationship' => 'mother', 'receives_academic' => true, 'receives_financial' => true]);
        }

        return $guardian;
    });
}

/** A parent account for a guardian record: a member with the Parent role whose account the record is linked to. */
function parentAccount(School $school, Guardian $guardian, ?User $user = null): User
{
    $user ??= User::factory()->create(['email' => $guardian->email ?? fake()->unique()->safeEmail()]);
    joinSchool($user, $school, SchoolRole::Parent);
    inSchool($school, fn () => $guardian->forceFill(['user_id' => $user->id])->save());

    return $user;
}

/** A student account linked to the student's own record. */
function studentAccount(School $school, Student $student, ?User $user = null): User
{
    $user ??= User::factory()->create();
    joinSchool($user, $school, SchoolRole::Student);
    inSchool($school, fn () => $student->forceFill(['user_id' => $user->id])->save());

    return $user;
}

/**
 * Phase 12: teaching roles reach only the students of the classes and streams they teach (StudentReach). Returns an
 * account with the role whose teaching staff record is class teacher of the student's class or, when the class already
 * has one, of the student's stream. A student who is not enrolled is first enrolled (by $actor, who needs
 * students.admit) in a new class with one stream, in the school's active year.
 */
function teacherOf(School $school, User $actor, Student $student, SchoolRole $role = SchoolRole::Teacher): User
{
    $staff = makeTeacher($school, $actor, 'Efua', 'Teacher');
    $user = teacherAccount($school, $staff, $role);

    if (inSchool($school, fn () => $student->currentEnrolment()->doesntExist())) {
        $class = makeClass($school, 'Basic 6', [], ['A']);
        inSchool($school, fn () => app(EnrolmentService::class)->enrol($actor, $student, [
            'academic_year_id' => AcademicYear::query()->where('status', 'active')->firstOrFail()->id,
            'school_class_id' => $class->id,
            'class_stream_id' => ClassStream::query()->where('school_class_id', $class->id)->value('id'),
        ]));
    }

    inSchool($school, function () use ($student, $staff) {
        $enrolment = $student->currentEnrolment()->firstOrFail();
        $class = SchoolClass::query()->findOrFail($enrolment->school_class_id);

        if ($class->class_teacher_id === null) {
            $class->forceFill(['class_teacher_id' => $staff->id])->save();
        } else {
            ClassStream::query()->findOrFail($enrolment->class_stream_id)->forceFill(['class_teacher_id' => $staff->id])->save();
        }
    });

    return $user;
}

/**
 * An examination for one class with a single subject (Mathematics: reused when the test already teaches it in the
 * class, created otherwise), marks entered and submitted for every given student, ready to publish. Every student in
 * the class needs a mark, or the paper cannot be submitted. Returns the examination.
 *
 * @param  array<int, array{0: Student, 1: int, 2: int}>  $marks  [student, class work /40, examination /100]
 */
function markedExamination(School $school, User $actor, SchoolClass $class, array $terms, array $marks): Examination
{
    if (! inSchool($school, fn () => Subject::query()->where('code', 'MATH')->exists())) {
        subjectFor($school, $actor, [$class], 'Mathematics', 'MATH');
    }

    $exam = makeExamination($school, $actor, $terms[2]);

    inSchool($school, function () use ($actor, $exam, $class, $marks) {
        app(ExaminationScheduleService::class)->generate($actor, $exam, $class);
        app(ExaminationService::class)->open($actor, $exam);
        [$ca, $paperExam] = AssessmentComponent::query()->where('examination_id', $exam->id)->orderBy('sort_order')->pluck('id')->all();

        foreach (ExaminationPaper::query()->where('examination_id', $exam->id)->get() as $paper) {
            $rows = [];

            foreach ($marks as [$student, $classWork, $examination]) {
                $rows[$student->id] = [$ca => ['score' => $classWork], $paperExam => ['score' => $examination]];
            }

            app(MarksService::class)->save($actor, $paper, $rows);
            app(MarksService::class)->submit($actor, $paper);
        }
    });

    return $exam;
}
