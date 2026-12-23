<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;

enum AdmissionSource: string
{
    use HasLabels;

    case NewAdmission = 'new_admission';
    case TransferIn = 'transfer_in';
    case Returning = 'returning';
    case Import = 'import';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::NewAdmission => 'New admission',
            self::TransferIn => 'Transfer from another school',
            self::Returning => 'Returning student',
            self::Import => 'Imported',
            self::Other => 'Other',
        };
    }
}
