<?php

use App\Enums\SchoolRole;
use App\Services\Academic\TeachingAssignmentService;
use App\Services\Examinations\ResultPublicationService;
use App\Services\Examinations\ResultsQuery;
use App\Services\Students\StudentNoteService;
use Illuminate\Auth\Access\AuthorizationException;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Phase 12 teacher and student portals. A teacher reaches the classes and streams of their own assignments only (no
| school-wide access); a student reaches their own record only. Both through the portal and through the school routes.
*/

beforeEach(function () {
    $this->f = portalSchools();
    $this->bright = $this->f['bright'];
    $this->owner = $this->f['owner'];
    $this->staff = makeTeacher($this->bright, $this->owner, 'Esther', 'Adjei');
    $this->teacher = teacherAccount($this->bright, $this->staff, SchoolRole::SubjectTeacher);
    $this->math = subjectFor($this->bright, $this->owner, [$this->f['basic1'], $this->f['basic2']], 'Mathematics', 'MATH');
    // Esther teaches Mathematics in Basic 1 A only.
    inSchool($this->bright, fn () => app(TeachingAssignmentService::class)->assign($this->owner, $this->staff, $this->f['basic1'], $this->f['streamA'], $this->math));
});

it('sends teachers to the portal and shows their own profile, classes and timetable', function () {
    $number = $this->staff->staff_number;

    $this->actingAs($this->teacher)->get(BRIGHT_SCHOOL)->assertRedirect(BRIGHT_PORTAL);

    $this->actingAs($this->teacher)->get(BRIGHT_PORTAL)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('portal/home')
            ->where('teacher.profile.staffNumber', $number)
            ->where('teacher.profile.name', 'Esther Adjei')
            ->has('teacher.classes', 1)
            ->where('teacher.classes.0.name', 'Basic 1 A')
            ->where('teacher.classes.0.subjects', ['Mathematics'])
            ->where('teacher.classes.0.students', 1)
            ->where('children', []));

    $this->actingAs($this->teacher)->get(BRIGHT_PORTAL.'/teaching/timetable')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('portal/teaching/timetable'));

    // Viewing the portal never changes the teacher's school identity.
    expect(inSchool($this->bright, fn () => $this->staff->fresh()->staff_number))->toBe($number);
});

it('keeps a teacher inside their own classes and streams (security test 3)', function () {
    $class = $this->f['basic1']->id;

    $this->actingAs($this->teacher)->get(BRIGHT_PORTAL."/teaching/classes/{$class}?stream={$this->f['streamA']->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('students.0.name', 'Ama Mensah')->has('students', 1));

    // The other stream of the same class, another class, and another school's class are not found.
    $this->actingAs($this->teacher)->get(BRIGHT_PORTAL."/teaching/classes/{$class}?stream={$this->f['streamB']->id}")->assertNotFound();
    $this->actingAs($this->teacher)->get(BRIGHT_PORTAL.'/teaching/classes/'.$this->f['basic2']->id)->assertNotFound();
    $this->actingAs($this->teacher)->get(BRIGHT_PORTAL.'/teaching/classes/'.$this->f['royalClass']->id)->assertNotFound();

    // The school's student records follow the same rule.
    $this->actingAs($this->teacher)->get(BRIGHT_SCHOOL.'/students')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('students.meta.total', 1)->where('students.data.0.name', 'Ama Mensah'));
    $this->actingAs($this->teacher)->get(BRIGHT_SCHOOL.'/students/'.$this->f['ama']->public_id)->assertOk();
    $this->actingAs($this->teacher)->get(BRIGHT_SCHOOL.'/students/'.$this->f['kofi']->public_id)->assertNotFound();
    $this->actingAs($this->teacher)->get(BRIGHT_SCHOOL.'/students/'.$this->f['yaw']->public_id)->assertNotFound();
    $this->actingAs($this->teacher)->post(BRIGHT_SCHOOL.'/students/'.$this->f['yaw']->public_id.'/notes', ['title' => 'Note', 'body' => 'Text', 'category' => 'general', 'visibility' => 'general'])->assertNotFound();

    // A teacher with no assignment reaches no student at all.
    $idle = teacherAccount($this->bright, makeTeacher($this->bright, $this->owner, 'Paul', 'Ofori'));
    $this->actingAs($idle)->get(BRIGHT_SCHOOL.'/students')->assertOk()->assertInertia(fn (Assert $page) => $page->where('students.meta.total', 0));
    $this->actingAs($idle)->get(BRIGHT_SCHOOL.'/students/'.$this->f['ama']->public_id)->assertNotFound();
});

it('hides unpublished results from teachers, and other classes\' results even when published (security test 4)', function () {
    $exam = markedExamination($this->bright, $this->owner, $this->f['basic1'], $this->f['brightTerms'], [[$this->f['ama'], 30, 80], [$this->f['kofi'], 20, 50]]);
    $query = app(ResultsQuery::class);

    expect(inSchool($this->bright, fn () => $query->classSheet($this->teacher, $exam->fresh(), $this->f['basic1'])))->toBeNull()
        ->and(inSchool($this->bright, fn () => $query->student($this->teacher, $this->f['ama'])))->toBe([]);
    $this->actingAs($this->teacher)->get(BRIGHT_SCHOOL.'/examinations/'.$exam->public_id.'/results')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('published', false)->where('sheet', null)->where('readiness', null));

    inSchool($this->bright, fn () => app(ResultPublicationService::class)->publish($this->owner, $exam));

    expect(inSchool($this->bright, fn () => $query->student($this->teacher, $this->f['ama'])))->toHaveCount(1);
    $this->actingAs($this->teacher)->get(BRIGHT_SCHOOL.'/results/students/'.$this->f['kofi']->public_id)->assertForbidden();
    expect(fn () => inSchool($this->bright, fn () => $query->classSheet($this->teacher, $exam->fresh(), $this->f['basic2'])))->toThrow(AuthorizationException::class);
});

it('shows a student only their own record, without staff notes or guardians (security test 2)', function () {
    $ama = $this->f['ama'];
    $student = studentAccount($this->bright, $ama);
    inSchool($this->bright, fn () => app(StudentNoteService::class)->create($this->owner, $ama, ['title' => 'Behaviour', 'category' => 'behaviour', 'body' => 'Private staff note about Ama.', 'visibility' => 'general']));
    feeStructure($this->bright, $this->owner, $this->f['tuition'], $this->f['brightYear']);
    billTerm($this->bright, $this->owner, $this->f['brightTerms'][2]);
    $kofiPayment = payFees($this->bright, $this->owner, $this->f['kofi'], '100.00');
    $amaInvoice = invoiceOf($this->bright, $ama);

    $this->actingAs($student)->get(BRIGHT_SCHOOL)->assertRedirect(BRIGHT_PORTAL);
    $response = $this->actingAs($student)->get(BRIGHT_PORTAL.'/my')->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('portal/my/show')
            ->where('profile.name', 'Ama Mensah')
            ->where('showFees', false)
            ->missing('notes')->missing('guardians'));
    expect($response->getContent())->not->toContain('Private staff note')->not->toContain('Akosua');

    // Fees appear only when the school chooses to show them to students.
    $this->actingAs($student)->get(BRIGHT_PORTAL.'/my/invoices/'.$amaInvoice->public_id)->assertNotFound();
    // The fixture school has no currency stored (fees fall back to GHS); the finance settings form requires one.
    academicSettings($this->bright, $this->owner, 'finance', ['show_fees_to_students' => true, 'currency' => 'GHS']);
    $this->actingAs($student)->get(BRIGHT_PORTAL.'/my?tab=fees')->assertInertia(fn (Assert $page) => $page->where('showFees', true)->has('fees.invoices', 1));
    $this->actingAs($student)->get(BRIGHT_PORTAL.'/my/invoices/'.$amaInvoice->public_id)->assertOk();

    // Another student's documents, records and the parent and teacher areas are out of reach.
    $this->actingAs($student)->get(BRIGHT_PORTAL.'/my/receipts/'.$kofiPayment->public_id)->assertNotFound();
    $this->actingAs($student)->get(BRIGHT_PORTAL.'/children/'.$this->f['kofi']->public_id)->assertNotFound();
    $this->actingAs($student)->get(BRIGHT_PORTAL.'/children/'.$ama->public_id)->assertNotFound();
    $this->actingAs($student)->get(BRIGHT_PORTAL.'/teaching')->assertNotFound();
    $this->actingAs($student)->get(BRIGHT_SCHOOL.'/students/'.$this->f['kofi']->public_id)->assertForbidden();
    $this->actingAs($student)->get(BRIGHT_SCHOOL.'/results/students/'.$ama->public_id)->assertForbidden();
});
