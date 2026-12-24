<?php

namespace App\Enums\Academic;

use App\Enums\Concerns\HasLabels;

/** What happens to a student at the end of an academic year. `Excluded` is a preview choice and is never stored as a promotion. */
enum PromotionDecision: string
{
    use HasLabels;

    /** Next class in the next academic year. */
    case Promoted = 'promoted';
    /** Same class again in the next academic year. */
    case Repeated = 'repeated';
    /** Leaves the school having completed its final class; no new enrolment. */
    case Graduated = 'graduated';
    /** Left unchanged in this run. */
    case Excluded = 'excluded';

    public function label(): string
    {
        return match ($this) {
            self::Promoted => 'Promote',
            self::Repeated => 'Repeat class',
            self::Graduated => 'Graduate',
            self::Excluded => 'Leave out',
        };
    }
}
