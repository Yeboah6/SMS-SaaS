<?php

namespace Database\Factories\Platform;

use App\Models\Platform\School;
use App\Models\Platform\SchoolProfile;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<SchoolProfile>
 */
class SchoolProfileFactory extends Factory
{
    protected $model = SchoolProfile::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'school_id' => School::factory(),
            'motto' => fake()->sentence(4),
            'description' => fake()->paragraph(),
            'founded_year' => fake()->numberBetween(1950, 2022),
            'district' => fake()->city(),
        ];
    }
}
