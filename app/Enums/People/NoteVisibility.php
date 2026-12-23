<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;
use App\Enums\Permission;

/**
 * Who may read a student note (besides the school context and students.view, which every note requires):
 * general: anyone who can view the student; academic: staff who manage notes; restricted: holders of
 * students.view_restricted_notes only.
 */
enum NoteVisibility: string
{
    use HasLabels;

    case General = 'general';
    case Academic = 'academic';
    case Restricted = 'restricted';

    public function label(): string
    {
        return match ($this) {
            self::General => 'All staff who can view the student',
            self::Academic => 'Staff who manage student notes',
            self::Restricted => 'Restricted (administrators)',
        };
    }

    public function permission(): ?Permission
    {
        return match ($this) {
            self::General => null,
            self::Academic => Permission::StudentsManageNotes,
            self::Restricted => Permission::StudentsViewRestrictedNotes,
        };
    }
}
