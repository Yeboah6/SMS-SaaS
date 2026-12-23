<?php

namespace App\Enums\People;

use App\Enums\Concerns\HasLabels;

enum Gender: string
{
    use HasLabels;

    case Female = 'female';
    case Male = 'male';
}
