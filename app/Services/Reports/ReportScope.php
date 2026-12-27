<?php

namespace App\Services\Reports;

use App\Models\User;
use App\Services\Academic\StudentReach;
use App\Services\Academic\TeacherScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Phase 14. Which part of the school a user's reports cover, using the rules the rest of the application already
 * applies (no new access rule):
 * - student figures follow StudentReach: school-wide for administrators and office roles; a teacher (portal member
 *   without school.dashboard.view or academics.all_classes) only counts students enrolled in the classes or streams
 *   they teach;
 * - attendance and academic figures follow TeacherScope, as the Phase 10 academic reports do: every class with
 *   academics.all_classes, otherwise the classes, streams and subjects the user teaches.
 *
 * Built per request from the current school's records; never cached or shared between users.
 */
class ReportScope
{
    private ?TeacherScope $teacher = null;

    private ?bool $studentsWide = null;

    public function __construct(private readonly User $user) {}

    public static function for(User $user): self
    {
        return new self($user);
    }

    public function user(): User
    {
        return $this->user;
    }

    public function studentsSchoolWide(): bool
    {
        return $this->studentsWide ??= app(StudentReach::class)->schoolWide($this->user);
    }

    public function academicAll(): bool
    {
        return $this->teacher()->all();
    }

    public function teacher(): TeacherScope
    {
        return $this->teacher ??= TeacherScope::for($this->user);
    }

    /** Restricts a query on student_enrolments (or anything with class and stream columns) to the user's students. */
    public function enrolments(Builder|QueryBuilder $query, string $class = 'school_class_id', string $stream = 'class_stream_id'): Builder|QueryBuilder
    {
        return $this->studentsSchoolWide() ? $query : $this->streams($query, $class, $stream);
    }

    /** Restricts attendance registers (or other class/stream rows) to the classes and streams the user may report on. */
    public function classes(Builder|QueryBuilder $query, string $class = 'school_class_id', string $stream = 'class_stream_id'): Builder|QueryBuilder
    {
        return $this->academicAll() ? $query : $this->streams($query, $class, $stream);
    }

    /** Class ids the user may pick in a class filter (null: every class). */
    public function classIds(bool $students = false): ?array
    {
        if ($students ? $this->studentsSchoolWide() : $this->academicAll()) {
            return null;
        }

        return $this->teacher()->classIds() ?? [];
    }

    /** What the figures cover, shown on every report. */
    public function label(bool $students = false): string
    {
        return ($students ? $this->studentsSchoolWide() : $this->academicAll())
            ? 'Whole school'
            : 'Only the classes and streams you teach';
    }

    private function streams(Builder|QueryBuilder $query, string $class, string $stream): Builder|QueryBuilder
    {
        $teacher = $this->teacher();
        $grants = collect($teacher->grants());
        $whole = $grants->whereNull('stream')->pluck('class')->unique()->values()->all();
        $streamGrants = $grants->whereNotNull('stream');

        return $query->where(fn ($q) => $q->whereIn($class, $whole ?: [0])
            ->orWhereIn($stream, $streamGrants->pluck('stream')->unique()->values()->all() ?: [0])
            ->orWhere(fn ($q) => $q->whereIn($class, $streamGrants->pluck('class')->unique()->values()->all() ?: [0])->whereNull($stream)));
    }
}
