<?php

namespace App\Enums;

enum SchoolType: string
{
    case Public = 'public';
    case Private = 'private';
    case FaithBased = 'faith_based';
    case International = 'international';
}
