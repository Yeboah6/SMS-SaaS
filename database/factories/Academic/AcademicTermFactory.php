<?php

namespace Database\Factories\Academic;

use App\Enums\AcademicStatus;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<AcademicTerm>
 */
class AcademicTermFactory extends Factory
{
    protected $model = AcademicTerm::class;

    public function configure(): static
    {
        return $this->afterMaking(function (AcademicTerm $term): void {
            if (! array_key_exists('school_id', $term->getAttributes())) {
                $term->school_id = AcademicYear::findOrFail($term->academic_year_id)->school_id;
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'academic_year_id' => AcademicYear::factory(),
            'name' => 'Term 1',
            'term_number' => 1,
            'start_date' => '2025-09-08',
            'end_date' => '2025-12-12',
            'status' => AcademicStatus::Planned,
        ];
    }

    public function active(): static
    {
        return $this->state(fn () => ['status' => AcademicStatus::Active]);
    }
}
