<?php

namespace App\Models\People;

use App\Enums\People\ContactMethod;
use App\Enums\People\Gender;
use App\Models\Concerns\BelongsToSchool;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/** A parent or guardian contact of the school. Needs no account; `user_id` is reserved for the future parent portal. */
#[Fillable([
    'first_name', 'middle_name', 'last_name', 'gender', 'phone', 'alternative_phone', 'email', 'address_line', 'city',
    'occupation', 'preferred_contact_method', 'notes',
])]
class Guardian extends Model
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
        return ['gender' => Gender::class, 'preferred_contact_method' => ContactMethod::class];
    }

    protected function fullName(): Attribute
    {
        return Attribute::get(fn (): string => trim(implode(' ', array_filter([$this->first_name, $this->middle_name, $this->last_name]))));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function students(): BelongsToMany
    {
        return $this->belongsToMany(Student::class)->using(GuardianStudent::class)
            ->withPivot(['id', 'school_id', 'relationship', 'is_primary', 'is_emergency_contact', 'can_pickup', 'receives_academic', 'receives_financial', 'notes'])
            ->withTimestamps();
    }
}
