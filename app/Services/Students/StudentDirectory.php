<?php

namespace App\Services\Students;

use App\Enums\People\EnrolmentStatus;
use App\Enums\People\StudentStatus;
use App\Enums\Permission;
use App\Models\People\Student;
use App\Models\User;
use App\Services\Academic\StudentReach;
use App\Services\People\AuthorizesActions;
use App\Support\Spreadsheet\SpreadsheetWriter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Server-side search and filtering of students, shared by the list page and the export, so an export contains
 * exactly what the filtered list shows. Queries run through the school-scoped model.
 */
class StudentDirectory
{
    use AuthorizesActions;

    public const FILTERS = ['search', 'status', 'class', 'stream', 'gender', 'year'];

    /**
     * Phase 12: with a viewer, only the students they may open (StudentReach: teachers see their own classes).
     *
     * @param  array<string, mixed>  $filters
     */
    public function query(array $filters, ?User $viewer = null): Builder
    {
        $search = trim((string) ($filters['search'] ?? ''));
        $enrolmentFilter = fn (Builder $q) => $q
            ->when($filters['year'] ?? null, fn ($q, $year) => $q->where('academic_year_id', $year), fn ($q) => $q->where('status', EnrolmentStatus::Active->value))
            ->when($filters['class'] ?? null, fn ($q, $class) => $q->where('school_class_id', $class))
            ->when($filters['stream'] ?? null, fn ($q, $stream) => $q->where('class_stream_id', $stream));

        $students = Student::query();

        if ($viewer !== null) {
            app(StudentReach::class)->restrict($viewer, $students);
        }

        return $students
            ->with(['currentEnrolment.schoolClass:id,name,code', 'currentEnrolment.stream:id,name'])
            ->when($search !== '', fn (Builder $q) => $q->where(function (Builder $q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where('admission_number', 'like', $like)
                    ->orWhere('first_name', 'like', $like)
                    ->orWhere('last_name', 'like', $like)
                    ->orWhere('middle_name', 'like', $like)
                    ->orWhere('phone', 'like', $like)
                    ->orWhere(DB::raw("CONCAT(first_name, ' ', last_name)"), 'like', $like);
            }))
            ->when(in_array($filters['status'] ?? null, StudentStatus::values(), true), fn ($q) => $q->where('status', $filters['status']))
            ->when($filters['gender'] ?? null, fn ($q, $gender) => $q->where('gender', $gender))
            ->when(($filters['class'] ?? null) || ($filters['stream'] ?? null) || ($filters['year'] ?? null), fn ($q) => $q->whereHas('enrolments', $enrolmentFilter))
            ->orderBy('last_name')->orderBy('first_name')->orderBy('id');
    }

    /**
     * Writes the filtered students to a CSV or XLSX file. Medical and support information is never exported; dates of
     * birth and contact details only for holders of students.view_sensitive.
     *
     * @param  array<string, mixed>  $filters
     * @return array{path: string, count: int, sensitive: bool}
     */
    public function export(User $actor, array $filters, string $format): array
    {
        $this->authorize($actor, Permission::StudentsExport);
        $sensitive = $this->allows($actor, Permission::StudentsViewSensitive);

        $headings = ['Admission number', 'First name', 'Middle name', 'Last name', 'Gender', 'Status', 'Class', 'Stream', 'Admission date'];

        if ($sensitive) {
            array_push($headings, 'Date of birth', 'Phone', 'Email', 'City', 'Region', 'Primary guardian', 'Guardian phone');
        }

        $rows = function () use ($filters, $sensitive, $actor) {
            foreach ($this->query($filters, $actor)->with('guardians')->lazy(500) as $student) {
                $enrolment = $student->currentEnrolment;
                $row = [
                    $student->admission_number, $student->first_name, $student->middle_name, $student->last_name,
                    $student->gender->label(), $student->status->label(), $enrolment?->schoolClass?->name, $enrolment?->stream?->name,
                    $student->admission_date?->toDateString(),
                ];

                if ($sensitive) {
                    $guardian = $student->guardians->firstWhere('pivot.is_primary', true);
                    array_push($row, $student->date_of_birth?->toDateString(), $student->phone, $student->email, $student->city, $student->region,
                        $guardian ? trim("{$guardian->first_name} {$guardian->last_name}") : null, $guardian?->phone);
                }

                yield $row;
            }
        };

        $count = $this->query($filters, $actor)->count();

        return ['path' => SpreadsheetWriter::write($format, $headings, $rows()), 'count' => $count, 'sensitive' => $sensitive];
    }
}
