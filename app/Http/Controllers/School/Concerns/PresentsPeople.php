<?php

namespace App\Http\Controllers\School\Concerns;

use App\Enums\AcademicStatus;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\SchoolClass;
use App\Models\People\Guardian;
use App\Models\People\StaffMember;
use App\Models\People\Student;
use App\Models\People\StudentEnrolment;
use App\Models\User;

/**
 * Compact Inertia payloads for people records. Internal ids, storage paths and (without students.view_sensitive)
 * medical details never leave the server; records are addressed by their public ULID.
 */
trait PresentsPeople
{
    /**
     * @return array<string, mixed>
     */
    protected function studentRow(Student $student): array
    {
        $enrolment = $student->currentEnrolment;

        return [
            'id' => $student->public_id,
            'admissionNumber' => $student->admission_number,
            'name' => $student->full_name,
            'gender' => $student->gender->label(),
            'status' => $student->status->value,
            'statusLabel' => $student->status->label(),
            'class' => $enrolment?->schoolClass?->name,
            'stream' => $enrolment?->stream?->name,
            'hasPhoto' => $student->photo_path !== null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function studentDetail(Student $student, User $viewer): array
    {
        $sensitive = $viewer->hasPermissionTo(Permission::StudentsViewSensitive->value);

        return $this->studentRow($student) + [
            'firstName' => $student->first_name,
            'middleName' => $student->middle_name,
            'lastName' => $student->last_name,
            'preferredName' => $student->preferred_name,
            'genderValue' => $student->gender->value,
            'dateOfBirth' => $student->date_of_birth?->toDateString(),
            'nationality' => $student->nationality,
            'placeOfBirth' => $student->place_of_birth,
            'phone' => $student->phone,
            'email' => $student->email,
            'addressLine' => $student->address_line,
            'city' => $student->city,
            'region' => $student->region,
            'country' => $student->country,
            'postalAddress' => $student->postal_address,
            'admissionDate' => $student->admission_date?->toDateString(),
            'admissionSource' => $student->admission_source?->value,
            'admissionYear' => $student->admissionYear?->name,
            'previousSchool' => $student->previous_school,
            'category' => $student->category,
            'statusChangedAt' => $student->status_changed_at?->toIso8601String(),
            'createdAt' => $student->created_at?->toIso8601String(),
            'sensitiveVisible' => $sensitive,
            'medicalInformation' => $sensitive ? $student->medical_information : null,
            'supportNeeds' => $sensitive ? $student->support_needs : null,
            'allowedStatuses' => array_map(fn ($s) => ['value' => $s->value, 'label' => $s->label()], $student->status->allowedTransitions()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function enrolmentRow(StudentEnrolment $enrolment): array
    {
        return [
            'id' => $enrolment->public_id,
            'year' => $enrolment->academicYear?->name,
            'class' => $enrolment->schoolClass?->name,
            'stream' => $enrolment->stream?->name,
            'status' => $enrolment->status->value,
            'statusLabel' => $enrolment->status->label(),
            'enrolledOn' => $enrolment->enrolled_on?->toDateString(),
            'endedOn' => $enrolment->ended_on?->toDateString(),
            'endReason' => $enrolment->end_reason,
            'assignments' => $enrolment->assignments->map(fn ($a) => [
                'class' => $a->schoolClass?->name,
                'stream' => $a->stream?->name,
                'from' => $a->effective_from?->toDateString(),
                'to' => $a->effective_to?->toDateString(),
                'reason' => $a->reason,
            ])->all(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function guardianRow(Guardian $guardian): array
    {
        return [
            'id' => $guardian->public_id,
            'name' => trim("{$guardian->first_name} {$guardian->middle_name} {$guardian->last_name}"),
            'phone' => $guardian->phone,
            'email' => $guardian->email,
            'occupation' => $guardian->occupation,
            'students' => $guardian->students_count ?? null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function staffRow(StaffMember $staff): array
    {
        return [
            'id' => $staff->public_id,
            'staffNumber' => $staff->staff_number,
            'name' => $staff->full_name,
            'jobTitle' => $staff->job_title,
            'department' => $staff->department,
            'phone' => $staff->phone,
            'email' => $staff->email,
            'identity' => $staff->internal_identity,
            'employmentStatus' => $staff->employment_status->value,
            'employmentStatusLabel' => $staff->employment_status->label(),
            'employmentType' => $staff->employment_type?->label(),
            'hasAccount' => $staff->user_id !== null,
            'hasPhoto' => $staff->photo_path !== null,
        ];
    }

    /**
     * Class, stream and year options for placement forms. Ids are internal but only resolve inside this school.
     *
     * @return array<string, mixed>
     */
    protected function placementOptions(): array
    {
        return [
            'years' => AcademicYear::query()->where('status', '!=', AcademicStatus::Closed->value)->orderByDesc('start_date')->get()
                ->map(fn (AcademicYear $y) => ['value' => (string) $y->getKey(), 'label' => $y->name.($y->status === AcademicStatus::Active ? ' (current)' : ''), 'current' => $y->status === AcademicStatus::Active])->all(),
            'classes' => SchoolClass::query()->where('status', RecordStatus::Active->value)->with(['streams' => fn ($q) => $q->where('status', RecordStatus::Active->value)])
                ->orderBy('level')->orderBy('name')->get()
                ->map(fn (SchoolClass $c) => [
                    'value' => (string) $c->getKey(),
                    'label' => $c->name,
                    'streams' => $c->streams->map(fn ($s) => ['value' => (string) $s->getKey(), 'label' => $s->name])->all(),
                ])->all(),
        ];
    }
}
