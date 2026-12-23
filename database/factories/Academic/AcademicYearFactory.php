<?php

namespace Database\Factories\Academic;

use App\Enums\AcademicStatus;
use App\Models\Academic\AcademicYear;
use App\Models\Platform\School;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AcademicYear>
 */
class AcademicYearFactory extends Factory
{
    protected $model = AcademicYear::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $startYear = fake()->unique()->numberBetween(2000, 2090);

        return [
            'school_id' => School::factory(),
            'name' => $startYear.'/'.($startYear + 1),
            'start_date' => "{$startYear}-09-01",
            'end_date' => ($startYear + 1).'-07-31',
            'status' => AcademicStatus::Planned,
        ];
    }

    public function active(): static
    {
        return $this->state(fn () => ['status' => AcademicStatus::Active]);
    }
}
