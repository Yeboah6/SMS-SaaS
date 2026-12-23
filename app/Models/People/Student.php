<?php

namespace App\Models\People;

use App\Enums\People\AdmissionSource;
use App\Enums\People\EnrolmentStatus;
use App\Enums\People\Gender;
use App\Enums\People\StudentStatus;
use App\Models\Academic\AcademicYear;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * A student's permanent record in one school. Independent of any login account and kept after the student leaves;
 * enrolments (one per academic year, at most one active) say where the student is.
 */
#[Fillable([
    'first_name', 'middle_name', 'last_name', 'preferred_name', 'date_of_birth', 'gender', 'nationality', 'place_of_birth',
    'phone', 'email', 'address_line', 'city', 'region', 'country', 'postal_address', 'admission_date', 'admission_source',
    'previous_school', 'category', 'medical_information', 'support_needs',
])]
#[Hidden(['medical_information', 'support_needs'])]
class Student extends Model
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
            'status' => StudentStatus::class,
            'gender' => Gender::class,
            'admission_source' => AdmissionSource::class,
            'date_of_birth' => 'date',
            'admission_date' => 'date',
            'status_changed_at' => 'datetime',
            'medical_information' => 'encrypted',
            'support_needs' => 'encrypted',
        ];
    }

    protected function fullName(): Attribute
    {
        return Attribute::get(fn (): string => trim(implode(' ', array_filter([$this->first_name, $this->middle_name, $this->last_name]))));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function admissionYear(): BelongsTo
    {
        return $this->belongsTo(AcademicYear::class, 'admission_academic_year_id');
    }

    public function enrolments(): HasMany
    {
        return $this->hasMany(StudentEnrolment::class)->orderByDesc('enrolled_on')->orderByDesc('id');
    }

    public function currentEnrolment(): HasOne
    {
        return $this->hasOne(StudentEnrolment::class)->where('status', EnrolmentStatus::Active->value);
    }

    public function guardians(): BelongsToMany
    {
        return $this->belongsToMany(Guardian::class)->using(GuardianStudent::class)
            ->withPivot(['id', 'school_id', 'relationship', 'is_primary', 'is_emergency_contact', 'can_pickup', 'receives_academic', 'receives_financial', 'notes'])
            ->withTimestamps();
    }

    public function notes(): HasMany
    {
        return $this->hasMany(StudentNote::class)->latest();
    }

    public function documents(): HasMany
    {
        return $this->hasMany(SchoolDocument::class)->latest();
    }
}
