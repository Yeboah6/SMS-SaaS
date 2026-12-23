<?php

namespace App\Models\People;

use App\Models\Concerns\BelongsToSchool;
use Illuminate\Database\Eloquent\Model;

/** A per-school counter, locked while a number is taken (see SequenceGenerator). */
class SchoolSequence extends Model
{
    use BelongsToSchool;
}
