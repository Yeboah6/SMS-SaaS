<?php

namespace App\Enums;

enum SettingValueType: string
{
    case String = 'string';
    case Integer = 'integer';
    case Decimal = 'decimal';
    case Boolean = 'boolean';
    /** Only for settings that are genuinely structured. */
    case Json = 'json';
}
