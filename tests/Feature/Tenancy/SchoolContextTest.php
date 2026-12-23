<?php

use App\Exceptions\Tenancy\MissingSchoolContextException;
use App\Services\Tenancy\SchoolContext;

beforeEach(fn () => $this->fixture = twoSchools());

it('starts unset and reports the platform or school state', function () {
    $context = app(SchoolContext::class);

    expect($context->isUnset())->toBeTrue()
        ->and($context->hasSchool())->toBeFalse()
        ->and($context->id())->toBeNull();

    $context->markPlatform();
    expect($context->isPlatform())->toBeTrue()->and($context->hasSchool())->toBeFalse();

    $context->set($this->fixture['bright']);
    expect($context->hasSchool())->toBeTrue()
        ->and($context->isPlatform())->toBeFalse()
        ->and($context->id())->toBe($this->fixture['bright']->id);

    $context->clear();
    expect($context->isUnset())->toBeTrue();
});

it('throws a clear exception when a school is required but missing', function () {
    app(SchoolContext::class)->schoolOrFail();
})->throws(MissingSchoolContextException::class);

it('restores the previous state after runAs, even when the callback throws', function () {
    $context = app(SchoolContext::class);
    $context->set($this->fixture['bright']);

    $result = $context->runAs($this->fixture['royal'], fn () => $context->id());
    expect($result)->toBe($this->fixture['royal']->id)->and($context->id())->toBe($this->fixture['bright']->id);

    try {
        $context->runAs($this->fixture['royal'], fn () => throw new RuntimeException('boom'));
    } catch (RuntimeException) {
    }

    expect($context->id())->toBe($this->fixture['bright']->id);

    $context->runAsPlatform(fn () => expect($context->isPlatform())->toBeTrue());
    expect($context->id())->toBe($this->fixture['bright']->id);
});

it('is a scoped service: a new instance is created after scoped instances are forgotten', function () {
    $first = app(SchoolContext::class);
    $first->set($this->fixture['bright']);

    app()->forgetScopedInstances();
    $second = app(SchoolContext::class);

    expect($second)->not->toBe($first)->and($second->isUnset())->toBeTrue();
});

it('establishes the correct context from the request host and clears it afterwards', function () {
    Route::middleware('web')->get('/__tenancy/whoami', fn () => response()->json([
        'school' => app(SchoolContext::class)->school()?->slug,
        'platform' => app(SchoolContext::class)->isPlatform(),
    ]));

    $this->getJson('http://brightfuture.platform.test/__tenancy/whoami')->assertOk()->assertExactJson(['school' => 'brightfuture', 'platform' => false]);
    expect(app(SchoolContext::class)->isUnset())->toBeTrue();

    $this->getJson('http://royalacademy.platform.test/__tenancy/whoami')->assertOk()->assertExactJson(['school' => 'royalacademy', 'platform' => false]);
    $this->getJson('http://admin.platform.test/__tenancy/whoami')->assertOk()->assertExactJson(['school' => null, 'platform' => true]);
    expect(app(SchoolContext::class)->isUnset())->toBeTrue();
});

it('does not leak the previous request context into the next one', function () {
    Route::middleware('web')->get('/__tenancy/whoami', fn () => response()->json(['school' => app(SchoolContext::class)->school()?->slug]));

    app(SchoolContext::class)->set($this->fixture['royal']);

    $this->getJson('http://brightfuture.platform.test/__tenancy/whoami')->assertExactJson(['school' => 'brightfuture']);
    $this->getJson('http://admin.platform.test/__tenancy/whoami')->assertExactJson(['school' => null]);
    $this->getJson('http://royalacademy.platform.test/__tenancy/whoami')->assertExactJson(['school' => 'royalacademy']);
});
