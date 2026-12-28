<?php

use App\Exceptions\Tenancy\MissingSchoolContextException;
use App\Exceptions\Tenancy\TenantViolationException;
use App\Jobs\Concerns\TenantAware;
use App\Jobs\Middleware\RestoreNotificationSchoolContext;
use App\Models\Concerns\BelongsToSchool;
use App\Models\People\Student;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Finder\Finder;

/*
| Phase 15: structural tenant-isolation checks over the whole application, so that a table, model, route or job added
| later without tenant protection fails here. The behaviour of the protection itself (school A cannot read, change or
| delete school B's records) is covered by Tenancy/DatabaseIsolationTest, Tenancy/RouteIsolationTest and the module
| tests; this file proves the protection is applied everywhere it has to be.
*/

/** Tables with a school_id that are deliberately not under the school scope, and why. */
const P15_UNSCOPED_SCHOOL_TABLES = [
    'class_subject' => 'pivot reached only through scoped classes and subjects; composite keys hold both to one school',
    'model_has_permissions' => 'Spatie team table: school_id is the team, read through the team context',
    'model_has_roles' => 'Spatie team table: school_id is the team, read through the team context',
    'roles' => 'Spatie team table: school roles carry their school, platform roles the platform team',
    'notifications' => 'Laravel notifications: NotificationCenter filters every read by the current school',
    'platform_audit_logs' => 'platform log: the school concerned, read on the platform only',
    'school_domains' => 'platform table used to resolve the school from the host',
    'school_registrations' => 'platform table: a registration has no school until it is approved',
    'sms_delivery_events' => 'platform reconciliation of provider reports, read on the platform only',
    'support_tickets' => 'platform support desk, read on the platform only',
];

/** @return array<string, class-string<Model>> table => model, for every concrete model in app/Models */
function p15Models(): array
{
    $models = [];

    foreach (Finder::create()->files()->name('*.php')->in(app_path('Models')) as $file) {
        $class = 'App\\Models\\'.str_replace(['/', '.php'], ['\\', ''], str_replace('\\', '/', $file->getRelativePathname()));

        if (class_exists($class) && is_subclass_of($class, Model::class) && ! (new ReflectionClass($class))->isAbstract()) {
            $models[(new $class)->getTable()] = $class;
        }
    }

    return $models;
}

function p15Scoped(string $class): bool
{
    return in_array(BelongsToSchool::class, class_uses_recursive($class), true);
}

it('puts every table that belongs to a school under the fail-closed school scope, except a fixed, documented list', function () {
    $tables = collect(DB::select("SELECT TABLE_NAME AS t FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'school_id'"))
        ->pluck('t')->sort()->values();
    $models = p15Models();

    $unscoped = $tables->reject(fn (string $t) => isset($models[$t]) && p15Scoped($models[$t]))->values()->all();

    expect($tables->count())->toBeGreaterThan(100)
        ->and($unscoped)->toBe(collect(array_keys(P15_UNSCOPED_SCHOOL_TABLES))->sort()->values()->all())
        // And no scoped model sits on a table without a school_id (the scope would query a missing column).
        ->and(collect($models)->filter(fn ($c, $t) => p15Scoped($c) && ! $tables->contains($t))->all())->toBe([]);
});

it('ties every school-owned row to an existing school in the database', function () {
    $columns = collect(DB::select(
        'SELECT c.TABLE_NAME AS t, rc.DELETE_RULE AS rule FROM information_schema.COLUMNS c '
        .'LEFT JOIN information_schema.KEY_COLUMN_USAGE k ON k.TABLE_SCHEMA = c.TABLE_SCHEMA AND k.TABLE_NAME = c.TABLE_NAME '
        ."AND k.COLUMN_NAME = 'school_id' AND k.REFERENCED_TABLE_NAME = 'schools' "
        .'LEFT JOIN information_schema.REFERENTIAL_CONSTRAINTS rc ON rc.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND rc.CONSTRAINT_NAME = k.CONSTRAINT_NAME '
        ."WHERE c.TABLE_SCHEMA = DATABASE() AND c.COLUMN_NAME = 'school_id'"
    ));

    // Only Spatie's team tables carry the school as a plain team number.
    expect($columns->whereNull('rule')->pluck('t')->sort()->values()->all())->toBe(['model_has_permissions', 'model_has_roles', 'roles'])
        // Records are never removed with their school by accident: most links refuse to let a school with records go.
        ->and($columns->where('rule', 'RESTRICT')->count())->toBeGreaterThan(90);
});

it('refuses to read any school-owned model without a school, and limits it to the current school inside one', function () {
    $f = peopleSchools();
    $scoped = collect(p15Models())->filter(fn ($c) => p15Scoped($c))->values();
    expect($scoped->count())->toBeGreaterThan(90);

    // No context at all (for example a console command that forgot to choose a school): every query refuses.
    app(SchoolContext::class)->clear();

    foreach ($scoped as $class) {
        expect(fn () => $class::query()->toBase())->toThrow(MissingSchoolContextException::class, null, $class);
    }

    // Inside a school: every query is limited to that school's id.
    inSchool($f['bright'], function () use ($scoped, $f) {
        foreach ($scoped as $class) {
            $wheres = $class::query()->toBase()->wheres;
            expect(collect($wheres)->contains(fn ($w) => ($w['column'] ?? null) === (new $class)->qualifyColumn('school_id') && ($w['value'] ?? null) === $f['bright']->id))
                ->toBeTrue("{$class} is limited to the current school");
        }

        // Creating a record for another school, moving one to another school or lifting the restriction is refused.
        expect(fn () => (new Student)->forceFill(['school_id' => $f['royal']->id])->save())->toThrow(TenantViolationException::class)
            ->and(fn () => Student::query()->withoutSchoolScope())->toThrow(TenantViolationException::class)
            ->and(fn () => Student::query()->forSchool($f['royal']))->toThrow(TenantViolationException::class);
    });
});

it('binds only school-scoped models to school and portal route parameters, so another school\'s id is not found', function () {
    $unscoped = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        /** @var RouteDefinition $route */
        if (! in_array(explode('/', $route->uri())[0], ['school', 'portal'], true)) {
            continue;
        }

        $uses = $route->getAction('uses');

        if (! is_string($uses)) {
            continue;
        }

        [$controller, $method] = str_contains($uses, '@') ? explode('@', $uses) : [$uses, '__invoke'];

        foreach ((new ReflectionMethod($controller, $method))->getParameters() as $parameter) {
            $type = $parameter->getType();

            if ($type instanceof ReflectionNamedType && ! $type->isBuiltin() && is_subclass_of($type->getName(), Model::class)
                && in_array($parameter->getName(), $route->parameterNames(), true) && ! p15Scoped($type->getName())) {
                $unscoped[] = "{$route->getName()}: {$type->getName()}";
            }
        }
    }

    expect($unscoped)->toBe([]);
});

it('runs every queued job and notification that works on school data inside its own school', function () {
    $queued = [];

    foreach (Finder::create()->files()->name('*.php')->in([app_path('Jobs'), app_path('Notifications')]) as $file) {
        $base = str_starts_with(str_replace('\\', '/', $file->getPath()), str_replace('\\', '/', app_path('Jobs'))) ? 'Jobs' : 'Notifications';
        $class = "App\\{$base}\\".str_replace(['/', '.php'], ['\\', ''], str_replace('\\', '/', $file->getRelativePathname()));

        if (class_exists($class) && is_subclass_of($class, ShouldQueue::class)) {
            $restoresNotificationSchool = method_exists($class, 'middleware')
                && str_contains((string) file_get_contents($file->getPathname()), class_basename(RestoreNotificationSchoolContext::class));
            $queued[$class] = match (true) {
                in_array(TenantAware::class, class_uses_recursive($class), true) => 'tenant-aware',
                $restoresNotificationSchool => 'notification context',
                default => 'none',
            };
        }
    }

    ksort($queued);

    expect($queued)->toBe([
        'App\\Jobs\\Communication\\DeliverAnnouncement' => 'tenant-aware',
        'App\\Jobs\\Communication\\NotifyResultsPublished' => 'tenant-aware',
        // A provider webhook is platform work: it finds its school from the payment it confirms.
        'App\\Jobs\\Payments\\ProcessPaymentWebhook' => 'none',
        'App\\Jobs\\Sms\\ProcessSmsBatch' => 'tenant-aware',
        'App\\Jobs\\Sms\\SendSmsMessage' => 'tenant-aware',
        'App\\Notifications\\Communication\\SchoolEmail' => 'notification context',
    ]);
});

it('caches no school data, so nothing can leak between schools through the cache', function () {
    $uses = [];

    foreach (Finder::create()->files()->name('*.php')->in(app_path()) as $file) {
        preg_match_all('/(Cache::|cache\(\)->)(remember\w*|put|add|forever|flexible|get|pull)\s*\(/', (string) file_get_contents($file->getPathname()), $m);

        if ($m[0] !== []) {
            $uses[] = $file->getRelativePathname();
        }
    }

    // Only locks are taken (Cache::lock for scheduled commands); no value is cached anywhere in the application.
    expect($uses)->toBe([]);
});
