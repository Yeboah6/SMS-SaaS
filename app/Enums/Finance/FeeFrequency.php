<?php

namespace App\Enums\Finance;

use App\Enums\Concerns\HasLabels;

/**
 * Termly: billed for every term of the academic year (or only the structure's term). Annual: billed once for the
 * academic year. One-time: billed once per student for the structure (admission, uniform and similar).
 */
enum FeeFrequency: string
{
    use HasLabels;

    case Termly = 'termly';
    case Annual = 'annual';
    case OneTime = 'one_time';

    public function label(): string
    {
        return match ($this) {
            self::Termly => 'Every term',
            self::Annual => 'Once a year',
            self::OneTime => 'One-time',
        };
    }
}
