<?php

namespace App\Enums;

/** Levels a school teaches. A school may offer several. */
enum EducationLevel: string
{
    case Nursery = 'nursery';
    case Kindergarten = 'kindergarten';
    case Primary = 'primary';
    case JuniorHigh = 'junior_high';
    case SeniorHigh = 'senior_high';
    case TechnicalVocational = 'technical_vocational';

    public function label(): string
    {
        return match ($this) {
            self::Nursery => 'Nursery / Creche',
            self::Kindergarten => 'Kindergarten',
            self::Primary => 'Primary',
            self::JuniorHigh => 'Junior High School',
            self::SeniorHigh => 'Senior High School',
            self::TechnicalVocational => 'Technical/Vocational',
        };
    }
}
