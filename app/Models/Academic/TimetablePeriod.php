<?php

namespace App\Models\Academic;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/** A time slot of the school day; breaks are slots in which no lesson can be scheduled. */
class TimetablePeriod extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['is_break' => 'boolean', 'sort_order' => 'integer'];
    }

    /** "08:00" from the stored "08:00:00". */
    public function startTime(): string
    {
        return substr((string) $this->starts_at, 0, 5);
    }

    public function endTime(): string
    {
        return substr((string) $this->ends_at, 0, 5);
    }
}
