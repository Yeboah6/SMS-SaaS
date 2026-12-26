<?php

namespace App\Services\Communication;

use App\Enums\Communication\AnnouncementAudience;
use App\Enums\People\EmploymentStatus;
use App\Enums\People\EnrolmentStatus;
use App\Enums\People\StaffCategory;
use App\Enums\SchoolRole;
use App\Models\Academic\ClassStream;
use App\Models\Academic\SchoolClass;
use App\Models\Academic\TeachingAssignment;
use App\Models\Access\SchoolMembership;
use App\Models\People\Guardian;
use App\Models\People\StaffMember;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Models\User;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Support\Facades\DB;

/**
 * Phase 12. Turns an announcement's audience into the accounts that receive it, on the server and from the current
 * school's records only (the browser only chooses groups and classes). Every recipient is an active member of the
 * school with an active account. Picking classes or streams narrows teachers (class teachers and open teaching
 * assignments there), parents (guardian accounts of current students there) and students (current students there);
 * staff and "everyone" are never narrowed.
 */
class AudienceResolver
{
    public function __construct(private readonly SchoolContext $context) {}

    /**
     * @param  array<int, AnnouncementAudience>  $audiences
     * @param  array<int, array{class: int, stream: int|null}>  $targets  empty: the whole school
     * @return array<int, string> user id => why they receive it (staff, teacher, parent, student or everyone)
     */
    public function resolve(array $audiences, array $targets = []): array
    {
        $members = $this->activeMembers();
        $recipients = [];
        $add = function (iterable $userIds, string $reason) use (&$recipients, $members): void {
            foreach ($userIds as $id) {
                $id = (int) $id;

                if (isset($members[$id]) && ! isset($recipients[$id])) {
                    $recipients[$id] = $reason;
                }
            }
        };

        // More specific reasons first, so a teacher who is also a parent is listed as a teacher.
        if (in_array(AnnouncementAudience::Teachers, $audiences, true)) {
            $add($this->teachers($targets), 'teacher');
        }

        if (in_array(AnnouncementAudience::Staff, $audiences, true)) {
            $add($this->staff(), 'staff');
        }

        if (in_array(AnnouncementAudience::Parents, $audiences, true)) {
            $add($this->parents($targets), 'parent');
        }

        if (in_array(AnnouncementAudience::Students, $audiences, true)) {
            $add($this->students($targets), 'student');
        }

        if (in_array(AnnouncementAudience::Everyone, $audiences, true)) {
            $add(array_keys($members), 'everyone');
        }

        ksort($recipients);

        return $recipients;
    }

    /**
     * Counts per reason, for the preview before publishing.
     *
     * @param  array<int, AnnouncementAudience>  $audiences
     * @param  array<int, array{class: int, stream: int|null}>  $targets
     * @return array<string, int>
     */
    public function preview(array $audiences, array $targets = []): array
    {
        $counts = ['total' => 0, 'staff' => 0, 'teacher' => 0, 'parent' => 0, 'student' => 0, 'everyone' => 0];

        foreach ($this->resolve($audiences, $targets) as $reason) {
            $counts[$reason]++;
            $counts['total']++;
        }

        return $counts;
    }

    /**
     * Active members with an active account: user id => true.
     *
     * @return array<int, true>
     */
    private function activeMembers(): array
    {
        $ids = SchoolMembership::query()->active()->pluck('user_id')->all();
        $active = User::query()->whereIn('id', $ids ?: [0])->get(['id', 'status'])->filter(fn (User $u) => $u->isActive())->modelKeys();

        return array_fill_keys(array_map('intval', $active), true);
    }

    /**
     * Members holding any role of this school other than Parent or Student.
     *
     * @return array<int, int>
     */
    private function staff(): array
    {
        return DB::table('model_has_roles')
            ->join('roles', 'roles.id', '=', 'model_has_roles.role_id')
            ->where('model_has_roles.'.config('permission.column_names.team_foreign_key'), $this->context->idOrFail())
            ->where('model_has_roles.model_type', (new User)->getMorphClass())
            ->whereNotIn('roles.name', [SchoolRole::Parent->value, SchoolRole::Student->value])
            ->pluck('model_has_roles.model_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * @param  array<int, array{class: int, stream: int|null}>  $targets
     * @return array<int, int>
     */
    private function teachers(array $targets): array
    {
        $staff = StaffMember::query()->where('category', StaffCategory::Teaching->value)
            ->where('employment_status', EmploymentStatus::Active->value)->whereNotNull('user_id');

        if ($targets !== []) {
            $staffIds = [];

            foreach ($targets as $t) {
                $staffIds[] = SchoolClass::query()->whereKey($t['class'])->value('class_teacher_id');

                $streams = ClassStream::query()->where('school_class_id', $t['class'])
                    ->when($t['stream'] !== null, fn ($q) => $q->whereKey($t['stream']))->pluck('class_teacher_id')->all();
                array_push($staffIds, ...$streams);

                $assigned = TeachingAssignment::query()->open()->where('school_class_id', $t['class'])
                    ->when($t['stream'] !== null, fn ($q) => $q->where(fn ($q) => $q->whereNull('class_stream_id')->orWhere('class_stream_id', $t['stream'])))
                    ->pluck('staff_member_id')->all();
                array_push($staffIds, ...$assigned);
            }

            $staff->whereIn('id', array_values(array_filter(array_unique($staffIds))) ?: [0]);
        }

        return $staff->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Current students (an active enrolment) in the targets, or anywhere.
     *
     * @param  array<int, array{class: int, stream: int|null}>  $targets
     * @return array<int, int>
     */
    private function currentStudentIds(array $targets): array
    {
        return StudentEnrolment::query()->where('status', EnrolmentStatus::Active->value)
            ->when($targets !== [], fn ($q) => $q->where(function ($q) use ($targets) {
                foreach ($targets as $t) {
                    $q->orWhere(fn ($q) => $q->where('school_class_id', $t['class'])->when($t['stream'] !== null, fn ($q) => $q->where('class_stream_id', $t['stream'])));
                }
            }))
            ->pluck('student_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * @param  array<int, array{class: int, stream: int|null}>  $targets
     * @return array<int, int>
     */
    private function parents(array $targets): array
    {
        $students = $this->currentStudentIds($targets);

        return Guardian::query()->whereNotNull('guardians.user_id')
            ->whereHas('students', fn ($q) => $q->whereIn('students.id', $students ?: [0]))
            ->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * @param  array<int, array{class: int, stream: int|null}>  $targets
     * @return array<int, int>
     */
    private function students(array $targets): array
    {
        $students = $this->currentStudentIds($targets);

        return Student::query()->whereIn('id', $students ?: [0])->whereNotNull('user_id')
            ->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}
