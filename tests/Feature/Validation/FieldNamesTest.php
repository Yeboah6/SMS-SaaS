<?php

use App\Support\FieldNames;
use Illuminate\Support\Facades\Validator;

/*
 * Validation messages name the field that caused them in words, never by its raw key (lang/en/validation.php and
 * App\Support\FieldNames, registered in AppServiceProvider).
 */

it('makes a readable name from any field key', function (string $key, string $name) {
    expect(FieldNames::guess($key, ['school_class_id' => 'class']))->toBe($name);
})->with([
    'plain' => ['first_name', 'first name'],
    'id suffix' => ['staff_member_id', 'staff member'],
    'ids suffix' => ['student_ids', 'students'],
    'boolean prefix' => ['is_active', 'active'],
    'abbreviations' => ['sms_allowance', 'SMS allowance'],
    'nested setting' => ['general.platform_name', 'platform name'],
    'list of values' => ['statuses.*', 'status'],
    'list of values (sent)' => ['class_ids.3', 'class'],
    'list keyed by id: no row number' => ['marks.*.*.score', 'score'],
    'named part inside a list' => ['decisions.*.school_class_id', 'class'],
]);

it('names the field in Laravel messages, with the row number for lists filled in row by row', function () {
    $errors = Validator::make(
        [
            'school_class_id' => 'x', 'q' => str_repeat('a', 130), 'storage_quota_mb' => null,
            'terms' => [['name' => 'Term 1'], ['name' => '']], 'marks' => ['15' => ['7' => ['score' => 'x']]],
            'starts_at' => '09:00', 'ends_at' => '08:00', 'first_name' => '',
        ],
        [
            'school_class_id' => 'integer', 'q' => 'max:120', 'storage_quota_mb' => 'required', 'terms.*.name' => 'required',
            'marks.*.*.score' => 'numeric', 'starts_at' => 'date_format:H:i', 'ends_at' => 'date_format:H:i|after:starts_at',
            'first_name' => 'required', 'academic_term_id' => 'required',
        ],
        [],
        ['first_name' => 'given name'],
    )->errors();

    expect($errors->first('school_class_id'))->toBe('The class field must be an integer.')
        ->and($errors->first('q'))->toBe('The search field must not be greater than 120 characters.')
        ->and($errors->first('storage_quota_mb'))->toBe('The storage allowance (MB) field is required.')
        ->and($errors->first('terms.1.name'))->toBe('The term 2 name field is required.')
        ->and($errors->first('marks.15.7.score'))->toBe('The score field must be a number.')
        ->and($errors->first('ends_at'))->toBe('The end time field must be a date after start time.')
        ->and($errors->first('academic_term_id'))->toBe('The term field is required.')
        // A name the form gives itself still wins.
        ->and($errors->first('first_name'))->toBe('The given name field is required.');
});

it('leaves messages written for a field unchanged', function () {
    $errors = Validator::make(['school_class_id' => null], ['school_class_id' => 'required'], ['school_class_id.required' => 'Choose a class.'])->errors();

    expect($errors->first('school_class_id'))->toBe('Choose a class.');
});

it('names the field in the messages real forms return', function () {
    $fixture = twoSchools();
    $payload = academicYearPayload();
    $payload['terms'][1]['name'] = '';

    $this->actingAs(schoolManager($fixture['bright']))->post('http://brightfuture.platform.test/school/settings/academic-years', $payload)
        ->assertSessionHasErrors(['terms.1.name' => 'The term 2 name field is required.']);

    $this->actingAs(makePlatformUser())->get('http://admin.platform.test/platform/schools?dir=sideways')
        ->assertSessionHasErrors(['dir' => 'The selected sort direction is invalid.']);
});
