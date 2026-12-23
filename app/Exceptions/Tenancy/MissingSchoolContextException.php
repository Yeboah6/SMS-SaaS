<?php

namespace App\Exceptions\Tenancy;

use RuntimeException;

class MissingSchoolContextException extends RuntimeException
{
    public static function required(string $what = 'This operation'): self
    {
        return new self("{$what} requires a school context. Resolve one from the request host, or run inside SchoolContext::runAs() or runAsPlatform().");
    }
}
