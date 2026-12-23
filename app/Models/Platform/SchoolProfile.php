<?php

namespace App\Models\Platform;

use App\Enums\SchoolCategory;
use App\Models\Concerns\BelongsToSchool;
use Database\Factories\Platform\SchoolProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'legal_name', 'category', 'education_levels', 'motto', 'description', 'founded_year', 'registration_number',
    'tax_identification_number', 'district', 'postal_address', 'website', 'logo_path', 'primary_color', 'secondary_color',
])]
class SchoolProfile extends Model
{
    /** @use HasFactory<SchoolProfileFactory> */
    use BelongsToSchool, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['founded_year' => 'integer', 'category' => SchoolCategory::class, 'education_levels' => 'array'];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}
