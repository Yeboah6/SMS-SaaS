<?php

namespace App\Models\Finance;

use App\Enums\People\RecordStatus;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ExpenseCategory extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['status' => RecordStatus::class];
    }

    public function expenses(): HasMany
    {
        return $this->hasMany(Expense::class);
    }
}
