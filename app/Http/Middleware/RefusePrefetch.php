<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * For GET routes that record or change something when they are opened: an announcement is marked read, an onboarding
 * step records progress, a school's private details write an audit entry, a payment return checks the payment, an export
 * is recorded. A prefetch (Inertia loading a page before its link is used, or a browser prefetching an address) is not a
 * visit, so none of that may happen.
 *
 * A prefetch gets 409 and the route does not run. For Inertia the response names the page (X-Inertia-Location): if the
 * link is then used, the browser opens the page with a normal request, and the page does its work then. A browser
 * discards a prefetch that did not succeed and opens the page normally.
 */
class RefusePrefetch
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->prefetch()) {
            return $next($request);
        }

        $headers = ['Cache-Control' => 'no-store'];

        if ($request->headers->has('X-Inertia')) {
            $headers['X-Inertia-Location'] = $request->fullUrl();
        }

        return response('', 409, $headers);
    }
}
