<?php

namespace Database\Factories\Platform;

use App\Enums\SettingValueType;
use App\Models\Platform\School;
use App\Models\Platform\SchoolSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SchoolSetting>
 */
class SchoolSettingFactory extends Factory
{
    protected $model = SchoolSetting::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'school_id' => School::factory(),
            'category' => 'general',
            'setting_key' => fake()->unique()->slug(2),
            'setting_value' => fake()->word(),
            'value_type' => SettingValueType::String,
        ];
    }
}
