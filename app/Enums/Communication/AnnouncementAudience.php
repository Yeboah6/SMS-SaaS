<?php

namespace App\Enums\Communication;

use App\Enums\Concerns\HasLabels;

/**
 * Phase 12. Who an announcement is for. "Everyone" is every active member of the school. Staff are members holding
 * any role other than Parent or Student; teachers are members linked to a teacher's staff record. Parents are members
 * linked to a guardian record of a current student, and students members linked to their own student record. Picking
 * classes or streams narrows teachers, parents and students to those classes; staff are never narrowed.
 */
enum AnnouncementAudience: string
{
    use HasLabels;

    case Everyone = 'everyone';
    case Staff = 'staff';
    case Teachers = 'teachers';
    case Parents = 'parents';
    case Students = 'students';

    public function label(): string
    {
        return match ($this) {
            self::Everyone => 'Everyone at the school',
            self::Staff => 'All staff',
            self::Teachers => 'Teachers',
            self::Parents => 'Parents and guardians',
            self::Students => 'Students',
        };
    }
}
