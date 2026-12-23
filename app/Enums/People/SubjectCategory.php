<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;

enum SubjectCategory: string
{
    use HasLabels;

    case Core = 'core';
    case Elective = 'elective';
    case Optional = 'optional';
    case CoCurricular = 'co_curricular';

    public function label(): string
    {
        return $this === self::CoCurricular ? 'Co-curricular' : ucfirst($this->value);
    }
}
