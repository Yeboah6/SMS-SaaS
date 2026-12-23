<?php

namespace App\Http\Middleware;

use App\Services\Authorization\PlatformAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/** Platform routes need at least one platform permission. A school role never counts. Does not need a membership. */
class EnsurePlatformAccess
{
    public function __construct(private readonly PlatformAccess $platform) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->platform->hasAnyPlatformPermission($request->user())) {
            throw new AccessDeniedHttpException('Platform access is required.');
        }

        return $next($request);
    }
}
