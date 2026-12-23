<?php

use App\Enums\SchoolFileCategory;
use App\Exceptions\Tenancy\MissingSchoolContextException;
use App\Exceptions\Tenancy\TenantViolationException;
use App\Jobs\Concerns\TenantAware;
use App\Models\Academic\AcademicYear;
use App\Services\Tenancy\SchoolContext;
use App\Services\Tenancy\SchoolStorage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ProbeSchoolJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, TenantAware;

    /** @var array<int, array{school: ?int, years: int}> */
    public static array $seen = [];

    public function __construct()
    {
        $this->captureSchoolContext();
    }

    public function handle(): void
    {
        self::$seen[] = [
            'school' => app(SchoolContext::class)->id(),
            'years' => AcademicYear::count(),
        ];
    }
}

class ProbePlatformJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, TenantAware;

    public static ?bool $platform = null;

    public function __construct()
    {
        $this->captureSchoolContext();
    }

    public function requiresSchool(): bool
    {
        return false;
    }

    public function handle(): void
    {
        self::$platform = app(SchoolContext::class)->isPlatform();
    }
}

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->context = app(SchoolContext::class);
    ProbeSchoolJob::$seen = [];
    ProbePlatformJob::$platform = null;
});

it('builds paths inside the current school\'s directory for every category', function () {
    $this->context->set($this->fixture['bright']);
    $storage = app(SchoolStorage::class);
    $id = $this->fixture['bright']->id;

    expect($storage->root())->toBe("schools/{$id}")
        ->and($storage->path(SchoolFileCategory::Logos, 'logo.png'))->toBe("schools/{$id}/logos/logo.png")
        ->and($storage->directory(SchoolFileCategory::ReportCards))->toBe("schools/{$id}/report-cards")
        ->and(collect(SchoolFileCategory::cases())->map->value->all())->toBe(['logos', 'students', 'staff', 'report-cards', 'invoices', 'documents', 'exports']);
});

it('uses different roots for different schools', function () {
    $this->context->set($this->fixture['bright']);
    $bright = app(SchoolStorage::class)->path(SchoolFileCategory::Documents, 'a.pdf');

    $this->context->set($this->fixture['royal']);
    $royal = app(SchoolStorage::class)->path(SchoolFileCategory::Documents, 'a.pdf');

    expect($bright)->not->toBe($royal);
});

it('refuses paths for another school and unsafe file names', function () {
    $this->context->set($this->fixture['bright']);
    $storage = app(SchoolStorage::class);

    expect(fn () => $storage->path(SchoolFileCategory::Documents, 'a.pdf', $this->fixture['royal']))->toThrow(TenantViolationException::class)
        ->and(fn () => $storage->path(SchoolFileCategory::Documents, '../secret.pdf'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $storage->path(SchoolFileCategory::Documents, 'a/b.pdf'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $storage->path(SchoolFileCategory::Documents, ''))->toThrow(InvalidArgumentException::class);
});

it('only accepts stored paths that belong to the current school', function () {
    $this->context->set($this->fixture['bright']);
    $storage = app(SchoolStorage::class);
    $own = $storage->path(SchoolFileCategory::Students, 'photo.jpg');
    $foreign = 'schools/'.$this->fixture['royal']->id.'/students/photo.jpg';

    expect($storage->assertOwned($own))->toBe($own)
        ->and(fn () => $storage->assertOwned($foreign))->toThrow(TenantViolationException::class)
        ->and(fn () => $storage->assertOwned("{$storage->root()}/../".$this->fixture['royal']->id.'/x'))->toThrow(TenantViolationException::class);
});

it('needs a school context to build paths without naming a school', function () {
    app(SchoolStorage::class)->root();
})->throws(MissingSchoolContextException::class);

it('does not store school files on a public disk by default', function () {
    expect(config('tenancy.storage.disk'))->toBe('local');
});

it('restores the dispatching school inside the job and clears the context afterwards', function () {
    $this->context->set($this->fixture['bright']);
    ProbeSchoolJob::dispatch();

    $this->context->set($this->fixture['royal']);
    ProbeSchoolJob::dispatch();

    $this->context->clear();

    expect(ProbeSchoolJob::$seen)->toBe([
        ['school' => $this->fixture['bright']->id, 'years' => 1],
        ['school' => $this->fixture['royal']->id, 'years' => 1],
    ])->and($this->context->isUnset())->toBeTrue();
});

it('puts back the context that was active before a synchronous job ran', function () {
    $this->context->set($this->fixture['bright']);
    ProbeSchoolJob::dispatch();

    expect($this->context->id())->toBe($this->fixture['bright']->id);
});

it('refuses to dispatch a tenant job without a school context', function () {
    $this->context->clear();

    ProbeSchoolJob::dispatch();
})->throws(MissingSchoolContextException::class);

it('runs platform jobs in the platform context', function () {
    $this->context->clear();
    ProbePlatformJob::dispatch();

    expect(ProbePlatformJob::$platform)->toBeTrue()->and($this->context->isUnset())->toBeTrue();
});

it('does not run a tenant job for a suspended school', function () {
    $this->context->set($this->fixture['bright']);
    $job = new ProbeSchoolJob;
    $this->fixture['bright']->update(['status' => 'suspended']);
    $this->context->clear();

    dispatch($job);

    expect(ProbeSchoolJob::$seen)->toBe([]);
});
