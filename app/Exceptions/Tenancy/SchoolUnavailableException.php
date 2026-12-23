<?php

namespace App\Exceptions\Tenancy;

use App\Enums\SchoolStatus;
use Symfony\Component\HttpKernel\Exception\HttpException;

class SchoolUnavailableException extends HttpException
{
    public function __construct(public readonly SchoolStatus $reason, public readonly string $schoolName)
    {
        parent::__construct($reason === SchoolStatus::Suspended ? 403 : 410, "School is {$reason->value}.");
    }
}
