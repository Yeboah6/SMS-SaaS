<?php

namespace App\Enums;

/** What kind of school it is. Ownership (public, private, ...) is SchoolType; levels taught are EducationLevel. */
enum SchoolCategory: string
{
    case Basic = 'basic';
    case Kindergarten = 'kindergarten';
    case Primary = 'primary';
    case JuniorHigh = 'junior_high';
    case SeniorHigh = 'senior_high';
    case TechnicalVocational = 'technical_vocational';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Basic => 'Basic school',
            self::Kindergarten => 'Kindergarten',
            self::Primary => 'Primary school',
            self::JuniorHigh => 'Junior High School',
            self::SeniorHigh => 'Senior High School',
            self::TechnicalVocational => 'Technical/Vocational school',
            self::Other => 'Other',
        };
    }
}
