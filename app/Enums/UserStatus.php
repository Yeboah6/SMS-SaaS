<?php

namespace App\Enums;

enum UserStatus: string
{
    /** The account may sign in. */
    case Active = 'active';
    /** The account may not authenticate anywhere. Independent of any school membership. */
    case Suspended = 'suspended';
}
