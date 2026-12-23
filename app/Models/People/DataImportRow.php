<?php

namespace App\Models\People;

use App\Enums\People\ImportRowStatus;
use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

class DataImportRow extends Model
{
    use BelongsToSchool;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['payload' => 'encrypted:array', 'errors' => 'array', 'status' => ImportRowStatus::class];
    }
}
