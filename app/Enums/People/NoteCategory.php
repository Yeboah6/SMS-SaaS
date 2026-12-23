<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;

enum NoteCategory: string
{
    use HasLabels;

    case General = 'general';
    case Academic = 'academic';
    case Behaviour = 'behaviour';
    case ParentCommunication = 'parent_communication';
    case Administrative = 'administrative';
    case Welfare = 'welfare';
    case Other = 'other';
}
