<?php

use App\Enums\DomainType;
use App\Enums\DomainVerificationStatus;
use App\Models\Platform\School;
use App\Models\Platform\SchoolDomain;
use Illuminate\Database\UniqueConstraintViolationException;

it('associates a domain with the correct school', function () {
    $school = School::factory()->create();
    $other = School::factory()->create();

    $domain = SchoolDomain::factory()->for($school)->create(['domain' => 'greenfield.sms.test']);

    expect($domain->school->is($school))->toBeTrue()
        ->and($school->domains()->count())->toBe(1)
        ->and($other->domains()->count())->toBe(0);
});

it('stores domains in lower case', function () {
    $domain = SchoolDomain::factory()->create(['domain' => '  Greenfield.SMS.test ']);

    expect($domain->domain)->toBe('greenfield.sms.test');
});

it('does not allow the same domain twice, even for different schools', function () {
    SchoolDomain::factory()->create(['domain' => 'taken.sms.test']);

    SchoolDomain::factory()->create(['domain' => 'TAKEN.sms.test']);
})->throws(UniqueConstraintViolationException::class);

it('allows only one primary domain per school', function () {
    $school = School::factory()->create();
    SchoolDomain::factory()->for($school)->primary()->create();

    SchoolDomain::factory()->for($school)->primary()->create();
})->throws(UniqueConstraintViolationException::class);

it('allows several non-primary domains and one primary per school', function () {
    $school = School::factory()->create();
    $other = School::factory()->create();

    SchoolDomain::factory()->for($school)->primary()->create();
    SchoolDomain::factory()->for($school)->count(2)->create();
    SchoolDomain::factory()->for($other)->primary()->create();

    expect($school->domains()->count())->toBe(3)
        ->and($school->primaryDomain()->first())->not->toBeNull()
        ->and(SchoolDomain::primary()->count())->toBe(2);
});

it('tracks domain type and verification status', function () {
    $domain = SchoolDomain::factory()->verified()->create();

    expect($domain->type)->toBe(DomainType::Subdomain)
        ->and($domain->verification_status)->toBe(DomainVerificationStatus::Verified)
        ->and(SchoolDomain::verified()->count())->toBe(1);
});

it('removes domains when a school is permanently deleted', function () {
    $school = School::factory()->create();
    SchoolDomain::factory()->for($school)->create();

    $school->forceDelete();

    expect(SchoolDomain::count())->toBe(0);
});
