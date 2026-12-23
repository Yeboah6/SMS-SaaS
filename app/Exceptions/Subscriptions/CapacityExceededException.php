<?php

namespace App\Exceptions\Subscriptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** An operation would take the school above its permitted active student capacity. */
class CapacityExceededException extends HttpException
{
    public function __construct(public readonly ?int $permitted, public readonly ?int $active, int $requested = 1)
    {
        parent::__construct(403, "This would exceed the school's permitted student capacity ({$active} active of {$permitted}, {$requested} requested).");
    }
}
