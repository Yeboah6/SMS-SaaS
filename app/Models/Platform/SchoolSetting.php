<?php

namespace App\Models\Platform;

use App\Enums\SettingValueType;
use App\Models\Concerns\BelongsToSchool;
use Database\Factories\Platform\SchoolSettingFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['category', 'setting_key', 'setting_value', 'value_type'])]
class SchoolSetting extends Model
{
    /** @use HasFactory<SchoolSettingFactory> */
    use BelongsToSchool, HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['value_type' => SettingValueType::class];
    }

    /** The stored text converted to the PHP type declared by `value_type`. */
    protected function typedValue(): Attribute
    {
        return Attribute::get(function (): mixed {
            $raw = $this->setting_value;

            if ($raw === null) {
                return null;
            }

            return match ($this->value_type) {
                SettingValueType::Integer => (int) $raw,
                SettingValueType::Decimal => (float) $raw,
                SettingValueType::Boolean => filter_var($raw, FILTER_VALIDATE_BOOLEAN),
                SettingValueType::Json => json_decode($raw, true, 512, JSON_THROW_ON_ERROR),
                default => $raw,
            };
        });
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}
