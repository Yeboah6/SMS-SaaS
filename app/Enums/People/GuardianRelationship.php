<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;

/** Built-in relationship types. Schools can add their own names in the people settings. */
enum GuardianRelationship: string
{
    use HasLabels;

    case Father = 'father';
    case Mother = 'mother';
    case Guardian = 'guardian';
    case Grandparent = 'grandparent';
    case Sibling = 'sibling';
    case Other = 'other';
}
