<?php

namespace App\Exceptions\Subscriptions;

use Symfony\Component\HttpKernel\Exception\HttpException;

/** The school's subscription does not grant the requested feature (or grants no access at all). */
class FeatureNotEntitledException extends HttpException
{
    public function __construct(public readonly ?string $feature = null)
    {
        parent::__construct(403, $feature === null
            ? 'The school does not have an active subscription.'
            : "The school's subscription does not include [{$feature}].");
    }
}
