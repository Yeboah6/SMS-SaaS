<?php

use App\Enums\People\StaffCategory;
use App\Enums\SchoolRole;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\Subject;
use App\Services\Academic\ClassService;
use App\Services\Academic\SubjectService;
use App\Services\People\StaffService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    $this->fixture = peopleSchools(capacity: 10);
    $this->bright = $this->fixture['bright'];
    $this->royal = $this->fixture['royal'];
    $this->year = $this->fixture['brightYear'];
    $this->manager = schoolManager($this->bright);
});

function makeSubject($school, $actor, string $name = 'Mathematics', string $code = 'MATH'): Subject
{
    return inSchool($school, fn () => app(SubjectService::class)->create($actor, ['name' => $name, 'code' => $code, 'category' => 'core', 'status' => 'active']));
}

it('creates classes with names and codes unique within the school, and a class teacher from the school\'s active teachers', function () {
    $payload = ['name' => 'Basic 1', 'code' => 'B1', 'level' => 1, 'status' => 'active'];
    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL.'/classes', $payload)->assertSessionHasNoErrors();
    $this->post(BRIGHT_SCHOOL.'/classes', $payload)->assertSessionHasErrors(['name' => 'Another class already uses this name or code.']);
    makeClass($this->royal, 'Basic 1');

    $class = inSchool($this->bright, fn () => SchoolClass::query()->sole());
    $url = BRIGHT_SCHOOL."/classes/{$class->public_id}";
    $royalTeacher = makeTeacher($this->royal, schoolManager($this->royal));
    $cook = makeTeacher($this->bright, $this->manager, 'Ama', 'Serwaa', StaffCategory::NonTeaching);
    $teacher = makeTeacher($this->bright, $this->manager);

    $this->put($url, $payload + ['class_teacher_id' => $royalTeacher->id])->assertSessionHasErrors(['class_teacher_id' => 'Choose an active teacher of this school.']);
    $this->put($url, $payload + ['class_teacher_id' => $cook->id])->assertSessionHasErrors('class_teacher_id');
    $this->put($url, $payload + ['class_teacher_id' => $teacher->id, 'capacity' => 30])->assertSessionHasNoErrors();
    expect(inSchool($this->bright, fn () => $class->fresh()->only(['class_teacher_id', 'capacity'])))->toBe(['class_teacher_id' => $teacher->id, 'capacity' => 30]);

    // The class's own capacity: it cannot drop below its active students, and a full class takes no one else.
    admitStudent($this->bright, $this->manager, $class, $this->year);
    admitStudent($this->bright, $this->manager, $class, $this->year, ['first_name' => 'Esi']);
    $this->put($url, $payload + ['capacity' => 1])->assertSessionHasErrors(['capacity' => 'The class has 2 active students; the capacity cannot be lower.']);
    $this->put($url, $payload + ['capacity' => 2])->assertSessionHasNoErrors();
    expect(fn () => admitStudent($this->bright, $this->manager, $class, $this->year, ['first_name' => 'Yaw']))->toThrow(ValidationException::class, 'Basic 1 is full (2 students).');

    $this->get($url)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('school/classes/show'));
    $this->get(BRIGHT_SCHOOL.'/classes/'.inSchool($this->royal, fn () => SchoolClass::query()->sole()->public_id))->assertNotFound();
});

it('keeps streams inside their class and checks them on admission', function () {
    $class = makeClass($this->bright, 'Basic 1');
    $other = makeClass($this->bright, 'Basic 2', streams: ['A']);
    $otherStream = inSchool($this->bright, fn () => ClassStream::query()->where('school_class_id', $other->id)->sole());
    $url = BRIGHT_SCHOOL."/classes/{$class->public_id}";
    $this->actingAs($this->manager);

    $this->post("{$url}/streams", ['name' => 'Gold', 'status' => 'active', 'capacity' => 20])->assertSessionHasNoErrors();
    $this->post("{$url}/streams", ['name' => 'Gold', 'status' => 'active'])->assertSessionHasErrors(['name' => 'This class already has a stream with this name.']);
    $gold = inSchool($this->bright, fn () => ClassStream::query()->where('name', 'Gold')->sole());

    $this->put("{$url}/streams/{$otherStream->id}", ['name' => 'X', 'status' => 'active'])->assertNotFound();
    $this->delete("{$url}/streams/{$otherStream->id}")->assertNotFound();

    $applicant = makeApplicant($this->bright, $this->manager);
    $enrol = fn (array $placement) => $this->post(BRIGHT_SCHOOL."/students/{$applicant->public_id}/enrol", $placement + ['academic_year_id' => $this->year->id, 'school_class_id' => $class->id]);
    $enrol([])->assertSessionHasErrors(['class_stream_id' => 'Choose a stream: this class is divided into streams.']);
    $enrol(['class_stream_id' => $otherStream->id])->assertSessionHasErrors(['class_stream_id' => 'Choose a stream of the selected class.']);
    $enrol(['class_stream_id' => $gold->id])->assertSessionHasNoErrors();

    $this->delete("{$url}/streams/{$gold->id}")->assertSessionHasErrors(['stream' => 'This stream has enrolment history and cannot be deleted. Make it inactive instead.']);
    $this->delete(BRIGHT_SCHOOL."/classes/{$other->public_id}/streams/{$otherStream->id}")->assertSessionHasNoErrors();

    $this->put("{$url}/streams/{$gold->id}", ['name' => 'Gold', 'status' => 'inactive'])->assertSessionHasNoErrors();
    $second = makeApplicant($this->bright, $this->manager, ['first_name' => 'Esi']);
    $this->post(BRIGHT_SCHOOL."/students/{$second->public_id}/enrol", ['academic_year_id' => $this->year->id, 'school_class_id' => $class->id, 'class_stream_id' => $gold->id])
        ->assertSessionHasErrors(['class_stream_id' => 'This stream is inactive.']);
});

it('deletes only classes without history or teachers, together with their streams and subject links', function () {
    $used = makeClass($this->bright, 'Basic 1');
    admitStudent($this->bright, $this->manager, $used, $this->year);
    $taught = makeClass($this->bright, 'Basic 2');
    inSchool($this->bright, fn () => app(StaffService::class)->assignTeaching($this->manager, makeTeacher($this->bright, $this->manager), $taught, null));
    $unused = makeClass($this->bright, 'Basic 3', streams: ['A']);
    $subject = makeSubject($this->bright, $this->manager);
    inSchool($this->bright, fn () => app(ClassService::class)->syncSubjects($this->manager, $unused, [['subject_id' => $subject->id]]));
    $this->actingAs($this->manager);

    $this->delete(BRIGHT_SCHOOL."/classes/{$used->public_id}")->assertSessionHasErrors(['class' => 'This class has enrolment history and cannot be deleted. Make it inactive instead.']);
    $this->delete(BRIGHT_SCHOOL."/classes/{$taught->public_id}")->assertSessionHasErrors(['class' => 'Remove the teachers assigned to this class first.']);
    $this->delete(BRIGHT_SCHOOL."/classes/{$unused->public_id}")->assertRedirect('/school/classes');

    expect(inSchool($this->bright, fn () => [
        SchoolClass::query()->whereKey($unused->id)->exists(),
        ClassStream::query()->where('school_class_id', $unused->id)->exists(),
        DB::table('class_subject')->where('school_class_id', $unused->id)->exists(),
        SchoolClass::query()->whereKey($used->id)->exists(),
    ]))->toBe([false, false, false, true]);
});

it('links subjects to classes of the same school only and keeps linked subjects', function () {
    $this->actingAs($this->manager)->post(BRIGHT_SCHOOL.'/subjects', ['name' => 'Mathematics', 'code' => 'MATH', 'category' => 'core', 'status' => 'active'])->assertSessionHasNoErrors();
    $this->post(BRIGHT_SCHOOL.'/subjects', ['name' => 'Maths', 'code' => 'MATH', 'category' => 'core', 'status' => 'active'])->assertSessionHasErrors(['name' => 'Another subject already uses this name or code.']);
    $math = inSchool($this->bright, fn () => Subject::query()->sole());
    $french = makeSubject($this->royal, schoolManager($this->royal), 'French', 'FRE');
    $class = makeClass($this->bright);
    $url = BRIGHT_SCHOOL."/classes/{$class->public_id}/subjects";

    $this->put($url, ['subjects' => [['subject_id' => $math->id], ['subject_id' => $french->id]]])->assertSessionHasErrors(['subjects' => 'Choose subjects of this school.']);
    $this->put($url, ['subjects' => [['subject_id' => $math->id, 'is_compulsory' => false]]])->assertSessionHasNoErrors();

    $links = DB::table('class_subject')->where('school_class_id', $class->id)->get();
    expect($links)->toHaveCount(1)
        ->and((int) $links[0]->subject_id)->toBe($math->id)
        ->and((int) $links[0]->school_id)->toBe($this->bright->id)
        ->and((bool) $links[0]->is_compulsory)->toBeFalse();

    $this->delete(BRIGHT_SCHOOL."/subjects/{$math->public_id}")->assertSessionHasErrors(['subject' => 'This subject is taught in classes or assigned to teachers. Make it inactive instead.']);
    $this->put($url, ['subjects' => []])->assertSessionHasNoErrors();
    $this->delete(BRIGHT_SCHOOL."/subjects/{$math->public_id}")->assertRedirect('/school/subjects');

    $this->get(BRIGHT_SCHOOL."/subjects/{$french->public_id}")->assertNotFound();

    // Teachers can see classes and subjects but cannot change them.
    $this->actingAs(schoolManager($this->bright, SchoolRole::Teacher));
    $this->get(BRIGHT_SCHOOL.'/subjects')->assertOk();
    $this->get(BRIGHT_SCHOOL.'/classes')->assertOk();
    $this->post(BRIGHT_SCHOOL.'/subjects', ['name' => 'Art', 'code' => 'ART', 'category' => 'elective', 'status' => 'active'])->assertForbidden();
    $this->put($url, ['subjects' => []])->assertForbidden();
});
