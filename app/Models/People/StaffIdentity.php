<?php

namespace App\Models\People;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** An internal identity given to a staff member. Retired identities are kept so they are never given to anyone else. */
class StaffIdentity extends Model
{
    use BelongsToSchool;

    public const ACTIVE = 'active';

    public const RETIRED = 'retired';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['assigned_at' => 'datetime', 'retired_at' => 'datetime'];
    }

    public function staffMember(): BelongsTo
    {
        return $this->belongsTo(StaffMember::class)->withTrashed();
    }
}
