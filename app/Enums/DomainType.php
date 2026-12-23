<?php

namespace App\Enums;

enum DomainType: string
{
    /** A host under the platform's own domain, for example `school.example.com`. */
    case Subdomain = 'subdomain';
    /** A domain owned by the school (future). */
    case Custom = 'custom';
}
