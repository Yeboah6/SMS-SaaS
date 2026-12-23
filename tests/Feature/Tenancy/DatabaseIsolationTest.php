<?php

use App\Exceptions\Tenancy\MissingSchoolContextException;
use App\Exceptions\Tenancy\TenantViolationException;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Platform\SchoolProfile;
use App\Models\Platform\SchoolSetting;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Database\Eloquent\ModelNotFoundException;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->context = app(SchoolContext::class);
});

it("does not let school A read school B's academic years", function () {
    $this->context->set($this->fixture['bright']);

    expect(AcademicYear::count())->toBe(1)
        ->and(AcademicYear::pluck('id')->all())->toBe([$this->fixture['brightYear']->id])
        ->and(AcademicYear::find($this->fixture['royalYear']->id))->toBeNull()
        ->and(AcademicYear::where('id', $this->fixture['royalYear']->id)->exists())->toBeFalse();

    AcademicYear::findOrFail($this->fixture['royalYear']->id);
})->throws(ModelNotFoundException::class);

it("does not let school A read school B's academic terms", function () {
    $this->context->set($this->fixture['bright']);

    expect(AcademicTerm::pluck('id')->all())->toBe([$this->fixture['brightTerm']->id])
        ->and(AcademicTerm::find($this->fixture['royalTerm']->id))->toBeNull();
});

it('ignores manipulated filters that ask for another school', function () {
    $this->context->set($this->fixture['bright']);

    expect(AcademicYear::where('school_id', $this->fixture['royal']->id)->count())->toBe(0)
        ->and(AcademicYear::whereIn('school_id', [$this->fixture['royal']->id, $this->fixture['bright']->id])->count())->toBe(1)
        ->and(AcademicYear::where('name', '2025/2026')->orWhere('school_id', $this->fixture['royal']->id)->count())->toBe(1);
});

it("does not let school A update school B's records", function () {
    $this->context->set($this->fixture['bright']);

    $affected = AcademicYear::whereKey($this->fixture['royalYear']->id)->update(['name' => 'HACKED']);

    expect($affected)->toBe(0);

    $this->context->runAsPlatform(fn () => expect(AcademicYear::find($this->fixture['royalYear']->id)->name)->toBe('2025/2026'));
});

it("does not let school A delete school B's records", function () {
    $this->context->set($this->fixture['bright']);

    expect(AcademicTerm::whereKey($this->fixture['royalTerm']->id)->delete())->toBe(0);

    $this->context->runAsPlatform(fn () => expect(AcademicTerm::find($this->fixture['royalTerm']->id))->not->toBeNull());
});

it('assigns school_id from the context when creating records', function () {
    $this->context->set($this->fixture['bright']);

    $year = AcademicYear::create(['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31']);

    expect($year->school_id)->toBe($this->fixture['bright']->id);
});

it('refuses to create records under another school id', function () {
    $this->context->set($this->fixture['bright']);

    $year = new AcademicYear(['name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31']);
    $year->school_id = $this->fixture['royal']->id;
    $year->save();
})->throws(TenantViolationException::class);

it('rejects a school_id sent through mass assignment', function () {
    $this->context->set($this->fixture['bright']);

    AcademicYear::create(['school_id' => $this->fixture['royal']->id, 'name' => '2026/2027', 'start_date' => '2026-09-01', 'end_date' => '2027-07-31']);
})->throws(Illuminate\Database\Eloquent\MassAssignmentException::class);

it('never lets school ownership change after creation', function () {
    $this->context->set($this->fixture['bright']);

    $year = AcademicYear::findOrFail($this->fixture['brightYear']->id);
    $year->school_id = $this->fixture['royal']->id;
    $year->save();
})->throws(TenantViolationException::class);

it('blocks ownership changes even in the platform context', function () {
    $this->context->markPlatform();

    $year = AcademicYear::findOrFail($this->fixture['brightYear']->id);
    $year->school_id = $this->fixture['royal']->id;
    $year->save();
})->throws(TenantViolationException::class);

it('does not expose another school through relationships', function () {
    $this->context->set($this->fixture['bright']);

    $term = AcademicTerm::firstOrFail();

    expect($term->academicYear->is($this->fixture['brightYear']))->toBeTrue()
        ->and($this->fixture['royal']->academicYears()->count())->toBe(0)
        ->and($this->fixture['bright']->academicYears()->count())->toBe(1);
});

it('scopes the profile and settings tables too', function () {
    $this->context->runAs($this->fixture['bright'], function () {
        SchoolProfile::create(['motto' => 'Bright']);
        SchoolSetting::create(['category' => 'general', 'setting_key' => 'theme', 'setting_value' => 'light']);
    });
    $this->context->runAs($this->fixture['royal'], function () {
        SchoolProfile::create(['motto' => 'Royal']);
        SchoolSetting::create(['category' => 'general', 'setting_key' => 'theme', 'setting_value' => 'dark']);
    });

    $this->context->runAs($this->fixture['bright'], fn () => expect(SchoolProfile::count())->toBe(1)
        ->and(SchoolProfile::first()->motto)->toBe('Bright')
        ->and(SchoolSetting::first()->setting_value)->toBe('light'));
});

it('fails closed when no context has been declared', function () {
    AcademicYear::count();
})->throws(MissingSchoolContextException::class);

it('refuses to create school-owned records without a school id and without a context', function () {
    $year = new AcademicYear(['name' => 'x', 'start_date' => '2026-01-01', 'end_date' => '2026-02-01']);
    $year->save();
})->throws(MissingSchoolContextException::class);

it('lets the platform read every school only through an explicit context', function () {
    $this->context->markPlatform();

    expect(AcademicYear::count())->toBe(2)
        ->and(AcademicYear::forSchool($this->fixture['royal'])->count())->toBe(1);
});

it('does not allow a school context to bypass the restriction', function () {
    $this->context->set($this->fixture['bright']);

    expect(fn () => AcademicYear::withoutSchoolScope()->count())->toThrow(TenantViolationException::class)
        ->and(fn () => AcademicYear::forSchool($this->fixture['royal'])->count())->toThrow(TenantViolationException::class)
        ->and(AcademicYear::forSchool($this->fixture['bright'])->count())->toBe(1);
});

it('still enforces same-school terms at the database level', function () {
    $this->context->markPlatform();

    AcademicTerm::factory()->for($this->fixture['brightYear'])->create(['school_id' => $this->fixture['royal']->id, 'term_number' => 2, 'name' => 'Term 2']);
})->throws(Illuminate\Database\QueryException::class);
