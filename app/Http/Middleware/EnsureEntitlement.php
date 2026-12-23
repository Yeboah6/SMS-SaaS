<?php

namespace App\Http\Middleware;

use App\Services\Subscriptions\EntitlementService;
use App\Services\Tenancy\SchoolContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For school routes of future modules: `entitled` requires a subscription that currently grants access,
 * `entitled:analytics.advanced` also requires the feature. Resolved on the server for the current tenant only.
 */
class EnsureEntitlement
{
    public function __construct(private readonly EntitlementService $entitlements) {}

    public function handle(Request $request, Closure $next, ?string $feature = null): Response
    {
        $entitlements = $this->entitlements->authorize(app(SchoolContext::class)->schoolOrFail(), $feature);
        $request->attributes->set('entitlements', $entitlements);

        return $next($request);
    }
}
