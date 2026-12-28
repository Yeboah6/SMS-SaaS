<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 15: browser security headers on every page and download of the web group.
 *
 * - The application cannot be framed by another site (clickjacking): X-Frame-Options and CSP frame-ancestors.
 * - Browsers must not guess a file's type (a document served as a download is never run as HTML): nosniff.
 * - Full addresses are not sent to other sites (school and record ids in paths): strict-origin-when-cross-origin.
 * - Camera, microphone and location are not offered to the page.
 * - Over HTTPS, browsers are told to keep using HTTPS (HSTS). Not over plain HTTP, where it would be ignored anyway.
 *
 * The content security policy is limited to directives that cannot break the pages (frame-ancestors, base-uri,
 * object-src); a script policy would need the Vite and Inertia set-up to be adapted and is left to deployment.
 * A header a response already carries (for example a stricter policy on a file) is never replaced.
 */
class SecurityHeaders
{
    /** @var array<string, string> */
    public const HEADERS = [
        'X-Frame-Options' => 'SAMEORIGIN',
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
        'Content-Security-Policy' => "frame-ancestors 'self'; base-uri 'self'; object-src 'none'",
    ];

    public const HSTS = 'max-age=31536000';

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        foreach (self::HEADERS as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        if ($request->isSecure() && ! $response->headers->has('Strict-Transport-Security')) {
            $response->headers->set('Strict-Transport-Security', self::HSTS);
        }

        return $response;
    }
}
