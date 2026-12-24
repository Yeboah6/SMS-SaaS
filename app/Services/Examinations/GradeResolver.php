<?php

namespace App\Services\Examinations;

use App\Models\Academic\GradingBand;
use Brick\Math\BigDecimal;
use Illuminate\Support\Collection;

/**
 * Turns a percentage into a grade of one of the school's own grading systems. Nothing about any national scale is
 * assumed: codes, ranges, remarks, grade points and pass marks all come from the school's bands. A score no band
 * covers resolves to null, and publishing refuses results with such a score.
 */
class GradeResolver
{
    /**
     * @param  Collection<int, GradingBand>  $bands
     */
    public function __construct(private readonly Collection $bands) {}

    public static function forSystem(int $gradingSystemId): self
    {
        return new self(GradingBand::query()->where('grading_system_id', $gradingSystemId)->orderBy('sort_order')->get());
    }

    /**
     * @return array{code: string, description: string|null, remark: string|null, grade_point: string|null, is_pass: bool}|null
     */
    public function resolve(string $score): ?array
    {
        $value = BigDecimal::of($score);

        foreach ($this->bands as $band) {
            if ($value->isGreaterThanOrEqualTo(BigDecimal::of($band->min_score)) && $value->isLessThanOrEqualTo(BigDecimal::of($band->max_score))) {
                return [
                    'code' => $band->code,
                    'description' => $band->description,
                    'remark' => $band->remark,
                    'grade_point' => $band->grade_point === null ? null : (string) $band->grade_point,
                    'is_pass' => (bool) $band->is_pass,
                ];
            }
        }

        return null;
    }

    /**
     * The grading key printed on report cards.
     *
     * @return array<int, array{code: string, range: string, description: string|null, remark: string|null, grade_point: string|null}>
     */
    public function key(): array
    {
        return $this->bands->map(fn (GradingBand $band) => [
            'code' => $band->code,
            'range' => BigDecimal::of($band->min_score)->strippedOfTrailingZeros().'–'.BigDecimal::of($band->max_score)->strippedOfTrailingZeros(),
            'description' => $band->description,
            'remark' => $band->remark,
            'grade_point' => $band->grade_point === null ? null : (string) $band->grade_point,
        ])->values()->all();
    }
}
