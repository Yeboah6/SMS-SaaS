<?php

namespace App\Models\People;

use App\Enums\People\EmploymentStatus;
use App\Enums\People\EmploymentType;
use App\Enums\People\Gender;
use App\Enums\People\StaffCategory;
use App\Models\Academic\TeachingAssignment;
use App\Models\Access\SchoolInvitation;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A person employed by the school. Teachers are staff with the teaching category; there is one record per person per
 * school, optionally linked to their global account.
 */
#[Fillable([
    'first_name', 'middle_name', 'last_name', 'gender', 'date_of_birth', 'phone', 'email', 'address_line', 'city', 'region',
    'employment_date', 'employment_type', 'job_title', 'department', 'qualifications', 'certifications', 'previous_experience',
    'specializations', 'emergency_contact_name', 'emergency_contact_phone', 'emergency_contact_relationship', 'notes',
])]
class StaffMember extends Model
{
    use BelongsToSchool, HasUlids, SoftDeletes;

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
        return [
            'category' => StaffCategory::class,
            'gender' => Gender::class,
            'employment_type' => EmploymentType::class,
            'employment_status' => EmploymentStatus::class,
            'date_of_birth' => 'date',
            'employment_date' => 'date',
            'status_changed_at' => 'datetime',
            'specializations' => 'array',
        ];
    }

    protected function fullName(): Attribute
    {
        return Attribute::get(fn (): string => trim(implode(' ', array_filter([$this->first_name, $this->middle_name, $this->last_name]))));
    }

    public function isTeacher(): bool
    {
        return $this->category === StaffCategory::Teaching;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(SchoolInvitation::class);
    }

    public function identities(): HasMany
    {
        return $this->hasMany(StaffIdentity::class)->latest('assigned_at');
    }

    public function teachingAssignments(): HasMany
    {
        return $this->hasMany(TeachingAssignment::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(SchoolDocument::class)->latest();
    }

    public function scopeTeachers(Builder $query): Builder
    {
        return $query->where('category', StaffCategory::Teaching->value);
    }
}
