<?php

namespace App\Models\Platform;

use App\Enums\SchoolStatus;
use App\Enums\SchoolType;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Onboarding\SchoolOnboarding;
use App\Models\Subscriptions\SchoolSubscription;
use Database\Factories\Platform\SchoolFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable([
    'name', 'slug', 'code', 'type', 'status', 'email', 'phone', 'address_line', 'city', 'region',
    'digital_address', 'country', 'timezone', 'currency', 'activated_at', 'suspended_at',
])]
class School extends Model
{
    /** @use HasFactory<SchoolFactory> */
    use HasFactory, HasUlids, SoftDeletes;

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
            'type' => SchoolType::class,
            'status' => SchoolStatus::class,
            'activated_at' => 'datetime',
            'suspended_at' => 'datetime',
        ];
    }

    public function domains(): HasMany
    {
        return $this->hasMany(SchoolDomain::class);
    }

    public function primaryDomain(): HasOne
    {
        return $this->hasOne(SchoolDomain::class)->where('is_primary', true);
    }

    public function profile(): HasOne
    {
        return $this->hasOne(SchoolProfile::class);
    }

    public function settings(): HasMany
    {
        return $this->hasMany(SchoolSetting::class);
    }

    public function onboarding(): HasOne
    {
        return $this->hasOne(SchoolOnboarding::class);
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(SchoolSubscription::class);
    }

    public function academicYears(): HasMany
    {
        return $this->hasMany(AcademicYear::class);
    }

    public function academicTerms(): HasMany
    {
        return $this->hasMany(AcademicTerm::class);
    }

    public function scopeStatus(Builder $query, SchoolStatus $status): Builder
    {
        return $query->where('status', $status->value);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->status(SchoolStatus::Active);
    }
}
