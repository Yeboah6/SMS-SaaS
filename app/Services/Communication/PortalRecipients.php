<?php

namespace App\Services\Communication;

use App\Models\Access\SchoolMembership;
use App\Models\People\Guardian;
use App\Models\People\Student;
use App\Models\User;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Phase 12. The accounts that may receive messages about a student: the portal accounts linked (through an accepted
 * portal invitation) to the student's guardians, and the student's own portal account. Only active members of the
 * current school are returned, so a suspended or revoked account, or an account of another school, gets nothing.
 */
class PortalRecipients
{
    /**
     * Guardian accounts of the student. $flag limits them to links that receive that kind of message
     * ('receives_academic' or 'receives_financial').
     *
     * @return Collection<int, User>
     */
    public function guardians(Student $student, ?string $flag = null): Collection
    {
        $userIds = Guardian::query()
            ->join('guardian_student', 'guardian_student.guardian_id', '=', 'guardians.id')
            ->where('guardian_student.student_id', $student->getKey())
            ->when($flag !== null, fn ($q) => $q->where('guardian_student.'.$flag, true))
            ->whereNotNull('guardians.user_id')
            ->pluck('guardians.user_id')->map(fn ($id) => (int) $id)->unique()->values()->all();

        return $this->activeMembers($userIds);
    }

    /** The student's own account, if linked and an active member. */
    public function student(Student $student): ?User
    {
        return $student->user_id ? $this->activeMembers([(int) $student->user_id])->first() : null;
    }

    /**
     * Guardian accounts for many students at once (a fixed number of queries, however many students), keyed by student
     * id. Students without such an account are left out. Same rules as guardians().
     *
     * @param  array<int, int>  $studentIds
     * @return array<int, Collection<int, User>> student id => accounts
     */
    public function guardiansByStudent(array $studentIds, ?string $flag = null): array
    {
        if ($studentIds === []) {
            return [];
        }

        $rows = DB::table('guardian_student')
            ->join('guardians', 'guardians.id', '=', 'guardian_student.guardian_id')
            ->whereIn('guardian_student.student_id', $studentIds)
            ->where('guardians.school_id', app(SchoolContext::class)->idOrFail())
            ->whereNull('guardians.deleted_at')
            ->whereNotNull('guardians.user_id')
            ->when($flag !== null, fn ($q) => $q->where('guardian_student.'.$flag, true))
            ->get(['guardian_student.student_id', 'guardians.user_id']);

        $users = $this->activeMembers($rows->pluck('user_id')->map(fn ($id) => (int) $id)->unique()->values()->all())->keyBy('id');
        $map = [];

        foreach ($rows as $row) {
            $user = $users->get((int) $row->user_id);

            if ($user !== null) {
                $map[(int) $row->student_id][$user->getKey()] = $user;
            }
        }

        return array_map(fn (array $accounts) => new Collection(array_values($accounts)), $map);
    }

    /**
     * The students' own accounts (linked and active members), keyed by user id.
     *
     * @param  iterable<Student>  $students
     * @return Collection<int, User>
     */
    public function studentAccounts(iterable $students): Collection
    {
        $ids = [];

        foreach ($students as $student) {
            if ($student->user_id) {
                $ids[] = (int) $student->user_id;
            }
        }

        return $this->activeMembers(array_values(array_unique($ids)))->keyBy('id');
    }

    /**
     * @param  array<int, int>  $userIds
     * @return Collection<int, User>
     */
    public function activeMembers(array $userIds): Collection
    {
        if ($userIds === []) {
            return new Collection;
        }

        $members = SchoolMembership::query()->active()->whereIn('user_id', $userIds)->pluck('user_id')->all();

        return User::query()->whereIn('id', $members ?: [0])->get()->filter(fn (User $u) => $u->isActive())->values();
    }
}
