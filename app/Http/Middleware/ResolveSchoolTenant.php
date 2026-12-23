<?php

namespace App\Http\Middleware;

use App\Exceptions\Tenancy\SchoolUnavailableException;
use App\Services\Authorization\SchoolMembershipService;
use App\Services\Tenancy\SchoolContext;
use App\Services\Tenancy\TenantResolver;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Establishes the tenant for every web request from the host name:
 * central platform host -> platform context; registered school domain -> that school; anything else -> 404.
 */
class ResolveSchoolTenant
{
    public function __construct(
        private readonly TenantResolver $resolver,
        private readonly SchoolContext $context,
        private readonly SchoolMembershipService $memberships,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $resolution = $this->resolver->resolve($request->getHost());

        $this->context->clear();
        $this->memberships->flush();

        if ($resolution->isPlatform()) {
            $this->context->markPlatform();
        } elseif ($resolution->isSchool()) {
            $this->context->set($resolution->school);
        } elseif ($resolution->isUnavailable()) {
            throw new SchoolUnavailableException($resolution->school->status, $resolution->school->name);
        } else {
            throw new NotFoundHttpException;
        }

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        $this->context->clear();
        $this->memberships->flush();
    }
}
