<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;

enum DocumentType: string
{
    use HasLabels;

    case BirthCertificate = 'birth_certificate';
    case Admission = 'admission';
    case PreviousSchoolRecord = 'previous_school_record';
    case Academic = 'academic';
    case Employment = 'employment';
    case Qualification = 'qualification';
    case Certification = 'certification';
    case Identification = 'identification';
    case Medical = 'medical';
    case Other = 'other';

    /**
     * @return array<int, self>
     */
    public static function forStudents(): array
    {
        return [self::BirthCertificate, self::Admission, self::PreviousSchoolRecord, self::Academic, self::Identification, self::Medical, self::Other];
    }

    /**
     * @return array<int, self>
     */
    public static function forStaff(): array
    {
        return [self::Employment, self::Qualification, self::Certification, self::Identification, self::Medical, self::Other];
    }
}
