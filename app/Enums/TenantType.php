<?php

namespace App\Enums;

enum TenantType: string
{
    /** A central platform host: no school. */
    case Platform = 'platform';
    /** A registered, available school domain. */
    case School = 'school';
    /** The school exists but its lifecycle status blocks access. */
    case Unavailable = 'unavailable';
    /** Not a platform host and not a usable school domain. */
    case Unknown = 'unknown';
}
