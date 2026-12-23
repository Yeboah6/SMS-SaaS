<?php

use App\Enums\SettingValueType;
use App\Models\Platform\School;
use App\Models\Platform\SchoolProfile;
use App\Models\Platform\SchoolSetting;
use Illuminate\Database\UniqueConstraintViolationException;

it('gives a school at most one profile', function () {
    $school = School::factory()->create();
    SchoolProfile::factory()->for($school)->create(['motto' => 'Knowledge first']);

    expect($school->profile()->first()->motto)->toBe('Knowledge first')
        ->and($school->profile()->first()->school->is($school))->toBeTrue();

    SchoolProfile::factory()->for($school)->create();
})->throws(UniqueConstraintViolationException::class);

it('removes the profile when a school is permanently deleted', function () {
    $school = School::factory()->create();
    SchoolProfile::factory()->for($school)->create();

    $school->forceDelete();

    expect(SchoolProfile::count())->toBe(0);
});

it('enforces one value per setting key within a school category', function () {
    $school = School::factory()->create();
    SchoolSetting::factory()->for($school)->create(['category' => 'general', 'setting_key' => 'motto_visible']);

    SchoolSetting::factory()->for($school)->create(['category' => 'general', 'setting_key' => 'motto_visible']);
})->throws(UniqueConstraintViolationException::class);

it('allows the same key in another category or another school', function () {
    $school = School::factory()->create();
    $other = School::factory()->create();

    SchoolSetting::factory()->for($school)->create(['category' => 'general', 'setting_key' => 'theme']);
    SchoolSetting::factory()->for($school)->create(['category' => 'finance', 'setting_key' => 'theme']);
    SchoolSetting::factory()->for($other)->create(['category' => 'general', 'setting_key' => 'theme']);

    expect($school->settings()->count())->toBe(2)
        ->and($other->settings()->count())->toBe(1);
});

it('converts stored setting values to their declared type', function () {
    $school = School::factory()->create();

    $make = fn (string $key, string $value, SettingValueType $type) => SchoolSetting::factory()->for($school)
        ->create(['setting_key' => $key, 'setting_value' => $value, 'value_type' => $type]);

    expect($make('terms', '3', SettingValueType::Integer)->typed_value)->toBe(3)
        ->and($make('late_fee', '2.5', SettingValueType::Decimal)->typed_value)->toBe(2.5)
        ->and($make('part_payments', 'true', SettingValueType::Boolean)->typed_value)->toBeTrue()
        ->and($make('grading', '{"pass":50}', SettingValueType::Json)->typed_value)->toBe(['pass' => 50])
        ->and($make('motto', 'Hello', SettingValueType::String)->typed_value)->toBe('Hello');
});
