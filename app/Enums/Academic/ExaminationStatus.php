<?php

namespace App\Enums\Academic;

use App\Enums\Concerns\HasLabels;

/**
 * Draft: being set up (components and papers). Open: marks are being entered. Published: results are released and
 * marks are locked; withdrawing the results (with a reason) reopens it for corrections.
 */
enum ExaminationStatus: string
{
    use HasLabels;

    case Draft = 'draft';
    case Open = 'open';
    case Published = 'published';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Open => 'Marks entry',
            self::Published => 'Published',
        };
    }
}
