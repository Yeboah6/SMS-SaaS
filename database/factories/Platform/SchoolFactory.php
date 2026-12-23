<?php

namespace Database\Factories\Platform;

use App\Enums\SchoolStatus;
use App\Enums\SchoolType;
use App\Models\Platform\School;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<School>
 */
class SchoolFactory extends Factory
{
    protected $model = School::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $name = fake()->unique()->company().' School';

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.fake()->unique()->numerify('###'),
            'type' => fake()->randomElement(SchoolType::cases()),
            'status' => SchoolStatus::Onboarding,
            'email' => fake()->unique()->safeEmail(),
            'phone' => '+23324'.fake()->numerify('#######'),
            'city' => fake()->randomElement(['Accra', 'Kumasi', 'Tamale', 'Takoradi']),
            'region' => fake()->randomElement(['Greater Accra', 'Ashanti', 'Northern', 'Western']),
        ];
    }

    public function active(): static
    {
        return $this->state(fn () => ['status' => SchoolStatus::Active, 'activated_at' => now()]);
    }

    public function suspended(): static
    {
        return $this->state(fn () => ['status' => SchoolStatus::Suspended, 'suspended_at' => now()]);
    }
}
