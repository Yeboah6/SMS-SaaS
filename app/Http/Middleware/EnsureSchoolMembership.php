<?php

namespace App\Http\Middleware;

use App\Services\Authorization\SchoolMembershipService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Runs after tenant resolution and authentication. A signed-in user may enter a school only through an active
 * membership of that school; the tenant itself was already resolved from the host by ResolveSchoolTenant.
 */
class EnsureSchoolMembership
{
    public function __construct(private readonly SchoolMembershipService $memberships) {}

    public function handle(Request $request, Closure $next): Response
    {
        $membership = $this->memberships->activeFor($request->user());

        if ($membership === null) {
            throw new AccessDeniedHttpException('You do not have access to this school.');
        }

        $request->attributes->set('membership', $membership);

        return $next($request);
    }
}
