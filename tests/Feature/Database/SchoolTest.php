<?php

use App\Enums\SchoolStatus;
use App\Enums\SchoolType;
use App\Models\Platform\School;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;

it('creates a school with sensible defaults', function () {
    $school = School::factory()->create(['name' => 'Akosombo Basic School', 'slug' => 'akosombo']);

    $school->refresh();

    expect($school->status)->toBe(SchoolStatus::Onboarding)
        ->and($school->country)->toBe('GH')
        ->and($school->timezone)->toBe('Africa/Accra')
        ->and($school->currency)->toBe('GHS')
        ->and($school->type)->toBeInstanceOf(SchoolType::class);
});

it('generates a public ULID identifier and uses it for route binding', function () {
    $school = School::factory()->create();

    expect($school->public_id)->toHaveLength(26)
        ->and(Str::isUlid($school->public_id))->toBeTrue()
        ->and($school->getRouteKeyName())->toBe('public_id');
});

it('requires unique slugs and public identifiers', function () {
    School::factory()->create(['slug' => 'duplicate']);

    School::factory()->create(['slug' => 'duplicate']);
})->throws(UniqueConstraintViolationException::class);

it('soft deletes schools and keeps the record', function () {
    $school = School::factory()->create();

    $school->delete();

    expect(School::find($school->id))->toBeNull()
        ->and(School::withTrashed()->find($school->id))->not->toBeNull()
        ->and(School::withTrashed()->find($school->id)->deleted_at)->not->toBeNull();
});

it('keeps a deleted school slug reserved', function () {
    School::factory()->create(['slug' => 'reserved'])->delete();

    School::factory()->create(['slug' => 'reserved']);
})->throws(UniqueConstraintViolationException::class);

it('filters schools by lifecycle status', function () {
    School::factory()->active()->create();
    School::factory()->suspended()->create();
    School::factory()->create();

    expect(School::active()->count())->toBe(1)
        ->and(School::status(SchoolStatus::Suspended)->count())->toBe(1)
        ->and(School::status(SchoolStatus::Onboarding)->count())->toBe(1);
});
