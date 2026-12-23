<?php

namespace App\Enums;

enum AcademicStatus: string
{
    /** Defined but not started. */
    case Planned = 'planned';
    /** The running year or term. At most one per school (database enforced). */
    case Active = 'active';
    /** Finished; kept for academic history. */
    case Closed = 'closed';
}
