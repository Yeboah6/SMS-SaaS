<?php

namespace App\Exceptions\Tenancy;

use Symfony\Component\HttpKernel\Exception\HttpException;

class TenantViolationException extends HttpException
{
    public function __construct(string $message = 'This action would cross a school boundary.')
    {
        parent::__construct(403, $message);
    }
}
