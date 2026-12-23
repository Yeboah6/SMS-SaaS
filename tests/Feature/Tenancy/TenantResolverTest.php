<?php

use App\Enums\DomainType;
use App\Enums\DomainVerificationStatus;
use App\Enums\SchoolStatus;
use App\Enums\TenantType;
use App\Models\Platform\School;
use App\Models\Platform\SchoolDomain;
use App\Services\Tenancy\TenantResolver;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->resolver = app(TenantResolver::class);
});

it('resolves each school host to its own school', function () {
    $bright = $this->resolver->resolve('brightfuture.platform.test');
    $royal = $this->resolver->resolve('royalacademy.platform.test');

    expect($bright->isSchool())->toBeTrue()
        ->and($bright->school->is($this->fixture['bright']))->toBeTrue()
        ->and($royal->school->is($this->fixture['royal']))->toBeTrue()
        ->and($bright->school->is($royal->school))->toBeFalse();
});

it('never resolves the central platform hosts to a school', function () {
    foreach (['platform.test', 'admin.platform.test', 'localhost'] as $host) {
        $resolution = $this->resolver->resolve($host);

        expect($resolution->isPlatform())->toBeTrue()->and($resolution->school)->toBeNull();
    }
});

it('rejects unknown hosts', function () {
    foreach (['unknown.platform.test', 'evil.example.com', 'platform.test.evil.com', '', 'bad host', '-bad.platform.test'] as $host) {
        expect($this->resolver->resolve($host)->type)->toBe(TenantType::Unknown);
    }
});

it('normalises case, ports and trailing dots', function () {
    foreach (['BrightFuture.Platform.TEST', 'brightfuture.platform.test:8000', 'brightfuture.platform.test.'] as $host) {
        expect($this->resolver->resolve($host)->school?->is($this->fixture['bright']))->toBeTrue();
    }

    expect($this->resolver->normalize('Example.COM:443'))->toBe('example.com')
        ->and($this->resolver->normalize('a b'))->toBeNull();
});

it('does not resolve an inactive domain', function () {
    SchoolDomain::where('domain', 'brightfuture.platform.test')->update(['is_active' => false]);

    expect(app(TenantResolver::class)->resolve('brightfuture.platform.test')->type)->toBe(TenantType::Unknown);
});

it('resolves a school through any of its active domains and identifies the primary one', function () {
    $alias = SchoolDomain::factory()->for($this->fixture['bright'])->create([
        'domain' => 'bf.platform.test',
        'verification_status' => DomainVerificationStatus::Verified,
    ]);

    $resolution = $this->resolver->resolve('bf.platform.test');

    expect($resolution->school->is($this->fixture['bright']))->toBeTrue()
        ->and($resolution->domain->is($alias))->toBeTrue()
        ->and($this->fixture['bright']->primaryDomain()->first()->domain)->toBe('brightfuture.platform.test');
});

it('never lets a reserved subdomain act as a school', function () {
    $school = School::factory()->active()->create();
    SchoolDomain::factory()->for($school)->create(['domain' => 'www.platform.test']);
    SchoolDomain::factory()->for($school)->create(['domain' => 'status.platform.test']);

    expect($this->resolver->resolve('www.platform.test')->type)->toBe(TenantType::Unknown)
        ->and($this->resolver->resolve('status.platform.test')->type)->toBe(TenantType::Unknown)
        ->and($this->resolver->isReservedSubdomain('ADMIN'))->toBeTrue();
});

it('only accepts subdomain domains that sit under the school suffix', function () {
    $school = School::factory()->active()->create();
    SchoolDomain::factory()->for($school)->create(['domain' => 'sneaky.example.org', 'type' => DomainType::Subdomain]);

    expect($this->resolver->resolve('sneaky.example.org')->type)->toBe(TenantType::Unknown);
});

it('requires custom domains to be verified', function () {
    $school = School::factory()->active()->create();
    $domain = SchoolDomain::factory()->for($school)->create([
        'domain' => 'www.myschool.edu.gh',
        'type' => DomainType::Custom,
        'verification_status' => DomainVerificationStatus::Pending,
    ]);

    expect($this->resolver->resolve('www.myschool.edu.gh')->type)->toBe(TenantType::Unknown);

    $domain->update(['verification_status' => DomainVerificationStatus::Verified]);
    app()->forgetScopedInstances();

    expect(app(TenantResolver::class)->resolve('www.myschool.edu.gh')->isSchool())->toBeTrue();
});

it('applies the lifecycle policy for each school status', function (SchoolStatus $status, TenantType $expected) {
    $this->fixture['bright']->update(['status' => $status]);

    expect(app(TenantResolver::class)->resolve('brightfuture.platform.test')->type)->toBe($expected);
})->with([
    'onboarding' => [SchoolStatus::Onboarding, TenantType::School],
    'active' => [SchoolStatus::Active, TenantType::School],
    'suspended' => [SchoolStatus::Suspended, TenantType::Unavailable],
    'deactivated' => [SchoolStatus::Deactivated, TenantType::Unavailable],
]);

it('treats an archived (soft-deleted) school as unknown but keeps its history', function () {
    $this->fixture['bright']->delete();

    expect(app(TenantResolver::class)->resolve('brightfuture.platform.test')->type)->toBe(TenantType::Unknown)
        ->and(School::withTrashed()->find($this->fixture['bright']->id))->not->toBeNull();
});

it('looks each host up once per resolver instance', function () {
    $resolver = app(TenantResolver::class);
    $resolver->resolve('brightfuture.platform.test');

    DB::enableQueryLog();
    $resolver->resolve('BRIGHTFUTURE.platform.test');
    $resolver->resolve('brightfuture.platform.test:8000');

    expect(DB::getQueryLog())->toBeEmpty();
});
