<?php

namespace App\Models\People;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Relations\Pivot;

/** The relationship between a guardian and a student, with contact and communication preferences. */
class GuardianStudent extends Pivot
{
    use BelongsToSchool;

    public $incrementing = true;

    protected $table = 'guardian_student';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'is_emergency_contact' => 'boolean',
            'can_pickup' => 'boolean',
            'receives_academic' => 'boolean',
            'receives_financial' => 'boolean',
        ];
    }
}
