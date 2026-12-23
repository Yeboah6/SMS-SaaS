<?php

namespace App\Models\Academic;

use App\Enums\EducationLevel;
use App\Enums\People\RecordStatus;
use App\Models\Concerns\BelongsToSchool;
use App\Models\People\StaffMember;
use App\Models\People\StudentEnrolment;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A class of the school's own structure (e.g. "Primary 4"). Students join it through enrolments. */
#[Fillable(['name', 'code', 'level', 'education_level', 'description', 'capacity', 'status', 'class_teacher_id'])]
class SchoolClass extends Model
{
    use BelongsToSchool, HasUlids;

    /**
     * @return array<int, string>
     */
    public function uniqueIds(): array
    {
        return ['public_id'];
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['status' => RecordStatus::class, 'education_level' => EducationLevel::class, 'level' => 'integer', 'capacity' => 'integer'];
    }

    public function streams(): HasMany
    {
        return $this->hasMany(ClassStream::class)->orderBy('name');
    }

    public function classTeacher(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class, 'class_teacher_id');
    }

    public function subjects(): BelongsToMany
    {
        return $this->belongsToMany(Subject::class, 'class_subject')->withPivot(['id', 'school_id', 'is_compulsory'])->withTimestamps()->orderBy('name');
    }

    public function enrolments(): HasMany
    {
        return $this->hasMany(StudentEnrolment::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', RecordStatus::Active->value);
    }
}
