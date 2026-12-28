<?php

use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Route;

/*
| Phase 15: an inventory of every route, so that a route added later without its checks fails here.
|
| - Every school, portal and platform route runs inside its tenant, signed in, with an active account and membership
|   (school) or platform access (platform).
| - Every one of them carries a `can:` permission check, except a fixed list whose controllers authorize the request
|   themselves (each is named below with how it is checked, and each has its own tests).
| - Everything that changes data is in the web group (session and CSRF), except the two provider webhooks, which are
|   authenticated by signature instead and rate limited.
| - The private disk is not served over HTTP.
*/

const P15_CONTROLLER_AUTHORIZED = [
    // The signed-in person's own account, notifications and announcement inbox (no other person's data).
    'school.account.show', 'school.account.profile', 'school.account.password', 'school.account.preferences',
    'school.notifications.index', 'school.notifications.read', 'school.notifications.read-all',
    'school.inbox.index', 'school.inbox.show',
    // The dashboard: each panel checks its own permission (SchoolDashboardSummary).
    'school.dashboard',
    // Finance pages open to either of two permissions, checked in the controller (authorizeView / canDownload / list).
    'school.finance.discounts.index', 'school.finance.discounts.show',
    'school.finance.scholarships.index', 'school.finance.scholarships.show',
    'school.finance.attachments.show', 'school.finance.students.lookup',
    // Suppliers: finance or inventory permissions (SupplierService::canView / canManage).
    'school.suppliers.index', 'school.suppliers.show', 'school.suppliers.create', 'school.suppliers.store',
    'school.suppliers.edit', 'school.suppliers.update',
    // Report cards: ReportCardController::assertCanView (published cards of reachable classes, drafts for remarkers).
    'school.report-cards.show', 'school.report-cards.pdf',
];

/** @return array<string, RouteDefinition> */
function p15Routes(): array
{
    return collect(Route::getRoutes()->getRoutes())->mapWithKeys(fn (RouteDefinition $r) => [implode('|', $r->methods()).' '.$r->uri() => $r])->all();
}

function p15Middleware(RouteDefinition $route): array
{
    return array_values(array_filter($route->gatherMiddleware(), 'is_string'));
}

it('keeps every school, portal and platform route inside its tenant, signed in and with its membership checks', function () {
    $groups = [
        'school' => ['web', 'tenant.school', 'auth', 'account.active', 'school.member'],
        'portal' => ['web', 'tenant.school', 'auth', 'account.active', 'school.member', 'can:portal.access'],
        'platform' => ['web', 'tenant.platform', 'auth', 'account.active', 'platform.access'],
    ];
    $counted = [];

    foreach (p15Routes() as $key => $route) {
        $group = explode('/', $route->uri())[0];

        if (! isset($groups[$group])) {
            continue;
        }

        $counted[$group] = ($counted[$group] ?? 0) + 1;
        $missing = array_diff($groups[$group], p15Middleware($route));
        expect($missing)->toBe([], "{$key} is missing ".implode(', ', $missing));
    }

    expect($counted['school'])->toBeGreaterThan(350)->and($counted['portal'])->toBeGreaterThan(20)->and($counted['platform'])->toBeGreaterThan(90);
});

it('checks a permission on every school, portal and platform route, or in the controller of a fixed, documented list', function () {
    $unchecked = collect(p15Routes())
        ->filter(fn (RouteDefinition $r) => in_array(explode('/', $r->uri())[0], ['school', 'portal', 'platform'], true))
        ->reject(fn (RouteDefinition $r) => collect(p15Middleware($r))->contains(fn (string $m) => str_starts_with($m, 'can:')))
        ->map(fn (RouteDefinition $r) => $r->getName())
        ->sort()->values()->all();

    // A new route without `can:` must either get one or be added here with the reason its controller is enough.
    expect($unchecked)->toBe(collect(P15_CONTROLLER_AUTHORIZED)->sort()->values()->all());
});

it('puts everything that changes data in the web group, except the signed and rate-limited provider webhooks', function () {
    $public = [];

    foreach (p15Routes() as $key => $route) {
        $writes = array_diff($route->methods(), ['GET', 'HEAD', 'OPTIONS']) !== [];
        $middleware = p15Middleware($route);

        if (str_starts_with($route->uri(), 'webhooks/')) {
            expect($middleware)->not->toContain('web')
                ->and(collect($middleware)->contains(fn ($m) => str_starts_with($m, 'throttle:')))->toBeTrue("{$key} is rate limited");

            continue;
        }

        if ($writes) {
            expect(in_array('web', $middleware, true))->toBeTrue("{$key} has session and CSRF protection");
        }

        if (! in_array(explode('/', $route->uri())[0], ['school', 'portal', 'platform', '_inertia'], true)) {
            $public[] = $key;
        }
    }

    // Everything reachable outside the three signed-in areas: sign-in and password reset, public registration,
    // invitations, the two webhooks and the health checks. Nothing else.
    expect(collect($public)->sort()->values()->all())->toBe(collect([
        'GET|HEAD /', 'GET|HEAD forgot-password', 'POST forgot-password', 'GET|HEAD health', 'GET|HEAD up',
        'GET|HEAD invitations/{token}', 'POST invitations/{token}/accept',
        'GET|HEAD login', 'POST login', 'POST logout',
        'GET|HEAD register', 'POST register', 'GET|HEAD register/confirm/{token}', 'POST register/confirm/{token}',
        'GET|HEAD register/sent', 'POST register/steps/{step}', 'GET|HEAD register/subdomain', 'GET|HEAD register/welcome',
        'POST reset-password', 'GET|HEAD reset-password/{token}',
        'GET|HEAD user/confirm-password', 'POST user/confirm-password', 'GET|HEAD user/confirmed-password-status',
    ])->sort()->values()->all());
});

it('limits the public forms that could be abused: sign-in, password reset, registration and invitations', function () {
    $routes = collect(Route::getRoutes()->getRoutes())->keyBy(fn (RouteDefinition $r) => implode('|', $r->methods()).' '.$r->uri());

    foreach ([
        'POST login' => 'throttle:login',
        'POST forgot-password' => 'throttle:password-reset',
        'POST reset-password' => 'throttle:password-reset',
        'POST register' => 'throttle:school-registration',
        'POST register/confirm/{token}' => 'throttle:10,1',
        'POST invitations/{token}/accept' => 'throttle:10,1',
        'POST user/confirm-password' => 'throttle:6,1',
    ] as $route => $throttle) {
        expect(p15Middleware($routes[$route]))->toContain($throttle);
    }
});

it('does not serve the private disk over HTTP', function () {
    expect(config('filesystems.disks.local.serve'))->toBeFalse()
        ->and(collect(Route::getRoutes()->getRoutes())->filter(fn (RouteDefinition $r) => str_starts_with($r->uri(), 'storage/'))->all())->toBe([]);

    // A guessed path to a private file is simply not a route (and never reaches a file).
    $this->get('http://admin.platform.test/storage/schools/1/documents/anything.pdf')->assertNotFound();
});
