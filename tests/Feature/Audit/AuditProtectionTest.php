<?php

use App\Enums\PlatformRole;
use App\Enums\SchoolRole;
use App\Models\Audit\PlatformAuditLog;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Platform\School;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Finder\Finder;

/*
| Phase 14.1: audit entries are append-only. Phase 14 stopped a single entry from being changed or removed (model
| events); this covers the bulk paths that skip model events (refused by AppendOnlyBuilder), the routes (there are none
| that change or remove an entry), and the application code itself (nothing but AuditLogger writes to the audit
| tables, and no raw query changes them). Recording entries through AuditLogger keeps working.
*/

beforeEach(function () {
    $f = peopleSchools(50);
    $this->bright = $f['bright'];
    $this->royal = $f['royal'];
    $this->owner = schoolManager($this->bright, SchoolRole::Proprietor);
    $this->super = makePlatformUser(PlatformRole::SuperAdmin);

    inSchool($this->bright, fn () => app(AuditLogger::class)->record('students.updated', null, ['field' => 'name'], actor: $this->owner));
    inSchool($this->royal, fn () => app(AuditLogger::class)->record('students.updated', null, ['field' => 'royal'], actor: $this->owner));
    inPlatform(fn () => app(AuditLogger::class)->record('schools.suspended', $this->bright, ['reason' => 'Unpaid'], $this->bright, $this->super));
});

/** Every row of both audit tables, read without the models, to prove nothing was changed. */
function p141AuditSnapshot(): array
{
    return [
        DB::table('school_audit_logs')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
        DB::table('platform_audit_logs')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(),
    ];
}

/**
 * The bulk calls that would change or remove audit rows without firing model events.
 *
 * @return array<string, Closure(): mixed>
 */
function p141BulkWrites(string $model, int $id): array
{
    return [
        'update' => fn () => $model::query()->update(['action' => 'forged']),
        'update one' => fn () => $model::query()->whereKey($id)->update(['action' => 'forged']),
        'delete' => fn () => $model::query()->whereKey($id)->delete(),
        'forceDelete' => fn () => $model::query()->forceDelete(),
        'truncate' => fn () => $model::truncate(),
        'truncate through query' => fn () => $model::query()->truncate(),
        'increment' => fn () => $model::query()->increment('user_id'),
        'decrement' => fn () => $model::query()->decrement('user_id'),
        'incrementEach' => fn () => $model::query()->incrementEach(['user_id' => 1]),
        'decrementEach' => fn () => $model::query()->decrementEach(['user_id' => 1]),
        'upsert' => fn () => $model::query()->upsert([['id' => $id, 'action' => 'forged']], ['id'], ['action']),
        'touch' => fn () => $model::query()->touch(),
        'updateOrInsert' => fn () => $model::query()->updateOrInsert(['id' => $id], ['action' => 'forged']),
        'updateFrom' => fn () => $model::query()->updateFrom(['action' => 'forged']),
        'destroy' => fn () => $model::destroy($id),
    ];
}

it('refuses every bulk change or removal of school and platform audit entries, leaving them as they were', function () {
    $before = p141AuditSnapshot();
    expect($before[0])->not->toBeEmpty()->and($before[1])->not->toBeEmpty();
    $schoolEntry = inSchool($this->bright, fn () => SchoolAuditLog::query()->value('id'));
    $platformEntry = inPlatform(fn () => PlatformAuditLog::query()->value('id'));

    foreach (p141BulkWrites(SchoolAuditLog::class, $schoolEntry) as $name => $write) {
        expect(fn () => inSchool($this->bright, $write))->toThrow(LogicException::class, 'Audit entries cannot be');
    }

    foreach (p141BulkWrites(PlatformAuditLog::class, $platformEntry) as $name => $write) {
        expect(fn () => inPlatform($write))->toThrow(LogicException::class, 'Audit entries cannot be');
    }

    expect(p141AuditSnapshot())->toBe($before);
});

it('refuses changing or removing a single entry of either log', function () {
    $before = p141AuditSnapshot();
    $school = inSchool($this->bright, fn () => SchoolAuditLog::query()->where('action', 'students.updated')->sole());
    $platform = inPlatform(fn () => PlatformAuditLog::query()->where('action', 'schools.suspended')->sole());

    // (The models also refuse mass assignment of any attribute, so update([...]) never reaches the database either.)
    expect(fn () => inSchool($this->bright, fn () => $school->forceFill(['action' => 'forged'])->save()))->toThrow(LogicException::class)
        ->and(fn () => inSchool($this->bright, fn () => $school->forceFill(['metadata' => null])->save()))->toThrow(LogicException::class)
        ->and(fn () => inSchool($this->bright, fn () => $school->fresh()->delete()))->toThrow(LogicException::class)
        ->and(fn () => inSchool($this->bright, fn () => $school->fresh()->update(['action' => 'forged'])))->toThrow(MassAssignmentException::class)
        ->and(fn () => inPlatform(fn () => $platform->forceFill(['action' => 'forged'])->save()))->toThrow(LogicException::class)
        ->and(fn () => inPlatform(fn () => $platform->fresh()->forceFill(['school_id' => null])->save()))->toThrow(LogicException::class)
        ->and(fn () => inPlatform(fn () => $platform->fresh()->delete()))->toThrow(LogicException::class)
        ->and(fn () => inPlatform(fn () => $platform->fresh()->increment('user_id')))->toThrow(LogicException::class)
        ->and(p141AuditSnapshot())->toBe($before);
});

it('still records new entries through AuditLogger and reads them back', function () {
    $schoolCount = DB::table('school_audit_logs')->count();
    $platformCount = DB::table('platform_audit_logs')->count();

    inSchool($this->bright, fn () => app(AuditLogger::class)->record('reports.exported', null, ['report' => 'students-population'], actor: $this->owner));
    inPlatform(fn () => app(AuditLogger::class)->record('platform.reports.exported', null, ['report' => 'schools-growth'], actor: $this->super));

    expect(DB::table('school_audit_logs')->count())->toBe($schoolCount + 1)
        ->and(DB::table('platform_audit_logs')->count())->toBe($platformCount + 1)
        ->and(inSchool($this->bright, fn () => SchoolAuditLog::query()->latest('id')->value('action')))->toBe('reports.exported')
        ->and(inSchool($this->royal, fn () => SchoolAuditLog::query()->pluck('action')->all()))->toContain('students.updated')->not->toContain('reports.exported')
        ->and(inPlatform(fn () => PlatformAuditLog::query()->latest('id')->value('action')))->toBe('platform.reports.exported');
});

it('has no route that changes or removes an audit entry, in the school or on the platform', function () {
    $routes = collect(Route::getRoutes()->getRoutes())->filter(fn ($r) => preg_match('#(^|/)(audit|activity)(/|$)#', $r->uri()));

    expect($routes->map(fn ($r) => $r->uri())->values()->all())->toContain('school/audit', 'school/audit/export', 'platform/activity', 'platform/activity/export');

    foreach ($routes as $route) {
        expect(array_diff($route->methods(), ['GET', 'HEAD']))->toBe([], "{$route->uri()} only reads");
    }

    $entry = inPlatform(fn () => PlatformAuditLog::query()->value('id'));
    $before = p141AuditSnapshot();

    foreach (['delete', 'put', 'patch', 'post'] as $method) {
        expect($this->actingAs($this->super)->{$method}("http://admin.platform.test/platform/activity/{$entry}", ['action' => 'forged'])->status())->toBeIn([404, 405])
            ->and($this->actingAs($this->owner)->{$method}(BRIGHT_SCHOOL.'/audit/'.inSchool($this->bright, fn () => SchoolAuditLog::query()->value('id')), ['action' => 'forged'])->status())->toBeIn([404, 405]);
    }

    expect(p141AuditSnapshot())->toBe($before);
});

it('writes to the audit tables only through AuditLogger, and never changes them with a raw query', function () {
    // Every PHP statement of the application (comments removed) that names an audit table or audit model.
    $writes = '/(->|::)\s*(update|updateOrInsert|updateFrom|upsert|insert|insertOrIgnore|insertUsing|insertGetId|delete|forceDelete|truncate|increment|decrement|incrementEach|decrementEach|touch|save|saveQuietly|create|forceCreate|firstOrCreate|updateOrCreate|destroy|forceFill|fill)\s*\(/i';
    $rawSql = '/\b(delete\s+from|truncate(\s+table)?|update|drop\s+table|alter\s+table|insert\s+into)\s+`?\w*audit_logs\b/i';
    $findings = [];
    $readers = [];

    foreach (Finder::create()->files()->name('*.php')->in([app_path(), base_path('routes'), base_path('config'), database_path('seeders')]) as $file) {
        $where = str_replace('\\', '/', substr($file->getPathname(), strlen(base_path()) + 1));
        $source = collect(token_get_all($file->getContents()))
            ->reject(fn ($t) => is_array($t) && in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true))
            ->map(fn ($t) => is_array($t) ? $t[1] : $t)->implode('');

        foreach (explode(';', $source) as $statement) {
            if (! preg_match('/audit_logs|SchoolAuditLog|PlatformAuditLog/', $statement) || preg_match('/^\s*(use|namespace)\s/', trim($statement))) {
                continue;
            }

            if (str_starts_with($where, 'app/Models/Audit/')) {
                continue;     // the audit models themselves (and their append-only builder)
            }

            if (preg_match($rawSql, $statement)) {
                $findings[] = "{$where}: raw SQL change of an audit table";
            }

            if (preg_match($writes, $statement, $m) && $where !== 'app/Services/Audit/AuditLogger.php') {
                $findings[] = "{$where}: {$m[2]}() on an audit table or model";
            }

            $readers[$where] = true;
        }
    }

    expect($findings)->toBe([])
        // The scan did look at the code that reads the logs (and at the one writer).
        ->and(array_keys($readers))->toContain('app/Services/Audit/AuditLogger.php', 'app/Services/Audit/SchoolAuditTrail.php', 'app/Services/Platform/PlatformActivityService.php', 'app/Services/Reports/StaffReports.php', 'app/Services/Platform/PlatformAnalytics.php');
});

it('keeps the audit tables\' links to schools from wiping a school\'s log', function () {
    // A school with audit entries cannot be removed from the database underneath its log (schools are only ever
    // soft-deleted by the application); removing a user keeps the entries and only clears who did it.
    $rules = collect(DB::select(
        'SELECT k.TABLE_NAME AS t, k.COLUMN_NAME AS c, rc.DELETE_RULE AS rule FROM information_schema.KEY_COLUMN_USAGE k '
        .'JOIN information_schema.REFERENTIAL_CONSTRAINTS rc ON rc.CONSTRAINT_NAME = k.CONSTRAINT_NAME AND rc.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA '
        ."WHERE k.TABLE_SCHEMA = DATABASE() AND k.TABLE_NAME IN ('school_audit_logs', 'platform_audit_logs') AND k.REFERENCED_TABLE_NAME IS NOT NULL"
    ))->mapWithKeys(fn ($r) => ["{$r->t}.{$r->c}" => $r->rule])->sortKeys()->all();

    expect($rules)->toBe([
        'platform_audit_logs.school_id' => 'SET NULL',
        'platform_audit_logs.user_id' => 'SET NULL',
        'school_audit_logs.school_id' => 'RESTRICT',
        'school_audit_logs.user_id' => 'SET NULL',
    ])->and(in_array(SoftDeletes::class, class_uses_recursive(School::class), true))->toBeTrue();

    $entries = DB::table('school_audit_logs')->where('school_id', $this->bright->id)->count();
    expect($entries)->toBeGreaterThan(0)
        ->and(fn () => DB::table('schools')->where('id', $this->bright->id)->delete())->toThrow(QueryException::class)
        ->and(DB::table('school_audit_logs')->where('school_id', $this->bright->id)->count())->toBe($entries);
});
