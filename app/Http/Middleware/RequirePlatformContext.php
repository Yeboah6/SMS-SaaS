<?php

namespace App\Http\Middleware;

use App\Services\Tenancy\SchoolContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Platform routes: they do not exist on a school's domain, so a school host can never reach them. */
class RequirePlatformContext
{
    public function __construct(private readonly SchoolContext $context) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->context->isPlatform()) {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }
}
