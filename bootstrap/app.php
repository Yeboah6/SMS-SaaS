<?php

use App\Exceptions\Tenancy\SchoolUnavailableException;
use App\Http\Controllers\Webhooks\PaymentWebhookController;
use App\Http\Controllers\Webhooks\SmsWebhookController;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureEntitlement;
use App\Http\Middleware\EnsurePlatformAccess;
use App\Http\Middleware\EnsureSchoolMembership;
use App\Http\Middleware\EnsureStudentInReach;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RefusePrefetch;
use App\Http\Middleware\RequirePlatformContext;
use App\Http\Middleware\RequireSchoolContext;
use App\Http\Middleware\ResolveSchoolTenant;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::middleware(['web', 'tenant.platform', 'auth', 'account.active', 'platform.access'])->prefix('platform')->name('platform.')
                ->group(base_path('routes/platform.php'));
            Route::middleware(['web', 'tenant.school', 'auth', 'account.active', 'school.member'])->prefix('school')->name('school.')
                ->group(base_path('routes/school.php'));
            Route::middleware(['web', 'tenant.school', 'auth', 'account.active', 'school.member'])->prefix('portal')->name('portal.')
                ->group(base_path('routes/portals.php'));

            // Payment provider webhooks (Phase 7): outside the web group, so no session, CSRF or tenant resolution.
            // Authenticated only by the provider's signature over the raw body; rate limited per IP.
            Route::post('/webhooks/payments/{provider}', PaymentWebhookController::class)
                ->middleware('throttle:payment-webhooks')
                ->where('provider', '[a-z]+')
                ->name('webhooks.payments');

            // SMS delivery reports (Phase 13): same rules. {provider} is the configured provider's public id; the report
            // counts only when the provider adapter verifies its signature with that provider's webhook secret.
            Route::post('/webhooks/sms/{provider}', SmsWebhookController::class)
                ->middleware('throttle:sms-webhooks')
                ->where('provider', '[0-9A-Za-z]{26}')
                ->name('webhooks.sms');
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Never trust X-Forwarded-Host: the tenant is derived from the real Host header only.
        $middleware->trustProxies(
            at: env('TRUSTED_PROXIES') === '*' ? '*' : (env('TRUSTED_PROXIES') ? array_map('trim', explode(',', (string) env('TRUSTED_PROXIES'))) : null),
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO,
        );

        // Enforced outside local development and tests: the platform hosts and subdomains of the school suffix.
        $middleware->trustHosts(
            at: fn (): array => [
                ...array_map(fn (string $host): string => '^'.preg_quote($host).'$', (array) config('tenancy.central_hosts')),
                '^[a-z0-9]([a-z0-9-]*[a-z0-9])?\\.'.preg_quote((string) config('tenancy.school_domain_suffix')).'$',
            ],
            subdomains: false,
        );

        $middleware->web(prepend: [
            ResolveSchoolTenant::class,
        ], append: [
            HandleInertiaRequests::class,
            // Phase 15: clickjacking, MIME-sniffing and referrer protection on every web response (and HSTS over HTTPS).
            SecurityHeaders::class,
        ]);

        $middleware->alias([
            'tenant.school' => RequireSchoolContext::class,
            'tenant.platform' => RequirePlatformContext::class,
            'account.active' => EnsureAccountIsActive::class,
            'school.member' => EnsureSchoolMembership::class,
            'platform.access' => EnsurePlatformAccess::class,
            'entitled' => EnsureEntitlement::class,
            'student.reach' => EnsureStudentInReach::class,
            // GET routes that record or change something (marking read, audit entries, payment checks) refuse prefetches.
            'no.prefetch' => RefusePrefetch::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson(),
        );

        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            $status = $response->getStatusCode();

            if ($request->expectsJson()) {
                return $response;
            }

            if ($exception instanceof SchoolUnavailableException) {
                return Inertia::render('errors/school-unavailable', [
                    'reason' => $exception->reason->value,
                    'schoolName' => $exception->schoolName,
                ])->toResponse($request)->setStatusCode($status);
            }

            if (! in_array($status, [403, 404], true)) {
                return $response;
            }

            return Inertia::render($status === 403 ? 'errors/access-denied' : 'errors/not-found')
                ->toResponse($request)
                ->setStatusCode($status);
        });
    })->create();
