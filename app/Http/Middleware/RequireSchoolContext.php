<?php

namespace App\Http\Middleware;

use App\Services\Tenancy\SchoolContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Routes that belong to a school: they do not exist on the central platform hosts. */
class RequireSchoolContext
{
    public function __construct(private readonly SchoolContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->context->hasSchool()) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
