<?php

use App\Enums\SchoolRole;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\GradingSystem;
use App\Models\Audit\SchoolAuditLog;
use App\Models\Platform\SchoolDomain;
use App\Models\Platform\SchoolProfile;
use App\Models\Platform\SchoolSetting;
use App\Models\User;
use App\Services\Tenancy\TenantResolver;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->fixture = twoSchools();
    $this->bright = $this->fixture['bright'];
    $this->royal = $this->fixture['royal'];
    $this->manager = schoolManager($this->bright);
    $this->url = 'http://brightfuture.platform.test/school/settings';
});

function brightAudit(string $action): bool
{
    return inSchool(test()->bright, fn () => SchoolAuditLog::query()->where('action', $action)->exists());
}

describe('access', function () {
    it('needs school.settings.manage for every settings page', function () {
        $teacher = User::factory()->create();
        joinSchool($teacher, $this->bright, SchoolRole::Teacher);

        foreach (['', '/profile', '/branding', '/domain', '/academic-years', '/grading', '/attendance', '/finance', '/notifications'] as $path) {
            $this->actingAs($teacher)->get($this->url.$path)->assertForbidden();
        }

        $this->put($this->url.'/attendance', [])->assertForbidden();
        $this->post($this->url.'/academic-years', academicYearPayload())->assertForbidden();
    });

    it('renders every settings page for a school manager', function () {
        $this->actingAs($this->manager);

        $this->get($this->url)->assertInertia(fn (Assert $page) => $page->component('school/settings/index')->where('onboarding', null)->has('sections.academic'));
        $this->get($this->url.'/profile')->assertInertia(fn (Assert $page) => $page->component('school/settings/profile')->where('information.name', 'Bright Future Academy'));
        $this->get($this->url.'/branding')->assertInertia(fn (Assert $page) => $page->component('school/settings/branding')->has('profile'));
        $this->get($this->url.'/domain')->assertInertia(fn (Assert $page) => $page->component('school/settings/domain')->where('domain.host', 'brightfuture.platform.test'));
        $this->get($this->url.'/academic-years')->assertInertia(fn (Assert $page) => $page->component('school/settings/academic-years/index')->has('years', 1));
        $this->get($this->url.'/academic-years/create')->assertInertia(fn (Assert $page) => $page->component('school/settings/academic-years/create'));
        $this->get($this->url.'/grading')->assertInertia(fn (Assert $page) => $page->component('school/settings/grading/index')->has('systems', 0));
        $this->get($this->url.'/grading/create')->assertInertia(fn (Assert $page) => $page->component('school/settings/grading/create'));
        $this->get($this->url.'/finance')->assertInertia(fn (Assert $page) => $page->component('school/settings/preferences')
            ->where('category', 'finance')->where('values.currency', 'GHS')->where('configured', false));
    });
});

describe('school profile and branding', function () {
    it('validates and saves the school information', function () {
        $this->actingAs($this->manager)->put($this->url.'/profile', ['name' => ''])->assertSessionHasErrors(['name', 'category', 'education_levels', 'region', 'city', 'phone', 'email']);
        $this->put($this->url.'/profile', registrationPayload(['name' => 'Bright Future International', 'website' => 'javascript:alert(1)']))->assertSessionHasErrors('website');
        $this->put($this->url.'/profile', registrationPayload(['name' => 'Bright Future International', 'education_levels' => ['primary', 'university']]))->assertSessionHasErrors('education_levels.1');

        $this->put($this->url.'/profile', registrationPayload(['name' => 'Bright Future International']))->assertSessionHasNoErrors();

        $profile = inSchool($this->bright, fn () => SchoolProfile::query()->sole());
        expect($this->bright->fresh()->name)->toBe('Bright Future International')
            ->and($profile->category->value)->toBe('basic')
            ->and($profile->education_levels)->toBe(['primary', 'junior_high'])
            ->and($this->royal->fresh()->name)->toBe('Royal Academy')
            ->and(brightAudit('school.profile.updated'))->toBeTrue();
    });

    it('accepts only #RRGGBB colours', function (string $colour, bool $valid) {
        $response = $this->actingAs($this->manager)->put($this->url.'/branding', ['primary_color' => $colour]);

        $valid ? $response->assertSessionHasNoErrors() : $response->assertSessionHasErrors('primary_color');
    })->with([['#1A5FD0', true], ['#abc', false], ['red', false], ['#12345G', false], ['url(javascript:x)', false]]);

    it('stores a validated logo under the school\'s own folder and replaces the old one', function () {
        Storage::fake('public');
        // Phase 13.1: an upload needs a configured storage allowance (a plan with storage set).
        storageAllowance($this->bright);
        $this->actingAs($this->manager);

        $this->post($this->url.'/branding/logo', ['logo' => UploadedFile::fake()->create('logo.pdf', 10, 'application/pdf')])->assertSessionHasErrors('logo');
        $this->post($this->url.'/branding/logo', ['logo' => UploadedFile::fake()->image('tiny.png', 10, 10)])->assertSessionHasErrors('logo');
        $this->post($this->url.'/branding/logo', ['logo' => UploadedFile::fake()->image('huge.png', 400, 400)->size(3000)])->assertSessionHasErrors('logo');

        $this->post($this->url.'/branding/logo', ['logo' => UploadedFile::fake()->image('logo.png', 256, 256)])->assertSessionHasNoErrors();
        $first = inSchool($this->bright, fn () => SchoolProfile::query()->sole()->logo_path);

        expect($first)->toStartWith("schools/{$this->bright->id}/logos/")->and($first)->not->toContain('logo.png');
        Storage::disk('public')->assertExists($first);

        $this->post($this->url.'/branding/logo', ['logo' => UploadedFile::fake()->image('new.jpg', 300, 300)])->assertSessionHasNoErrors();
        $second = inSchool($this->bright, fn () => SchoolProfile::query()->sole()->logo_path);

        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);

        $this->delete($this->url.'/branding/logo')->assertSessionHasNoErrors();
        Storage::disk('public')->assertMissing($second);
        expect(brightAudit('school.branding.logo_updated'))->toBeTrue();
    });
});

describe('academic years and terms', function () {
    it('creates a year with any number of terms and makes it current', function () {
        $payload = academicYearPayload(['make_current' => false]);
        $payload['terms'][2]['end_date'] = '2096-07-10';
        $payload['terms'][] = ['id' => null, 'name' => 'Vacation term', 'code' => 'T4', 'sequence' => 4, 'start_date' => '2096-07-15', 'end_date' => '2096-07-28'];

        $this->actingAs($this->manager)->post($this->url.'/academic-years', $payload)->assertSessionHasNoErrors();

        $year = inSchool($this->bright, fn () => AcademicYear::query()->where('code', '2095-96')->sole());
        expect(inSchool($this->bright, fn () => $year->terms()->count()))->toBe(4)
            ->and(brightAudit('academic_year.created'))->toBeTrue();
    });

    it('rejects invalid calendars', function (array $overrides, string $error) {
        $this->actingAs($this->manager)->post($this->url.'/academic-years', academicYearPayload($overrides))->assertSessionHasErrors($error);
    })->with([
        'end before start' => [['end_date' => '2095-01-01'], 'end_date'],
        'term outside year' => [['terms' => [['id' => null, 'name' => 'Term 1', 'code' => 'T1', 'sequence' => 1, 'start_date' => '2095-08-01', 'end_date' => '2095-12-17']]], 'terms.0.start_date'],
        'overlapping terms' => [['terms' => [
            ['id' => null, 'name' => 'Term 1', 'code' => 'T1', 'sequence' => 1, 'start_date' => '2095-09-06', 'end_date' => '2095-12-17'],
            ['id' => null, 'name' => 'Term 2', 'code' => 'T2', 'sequence' => 2, 'start_date' => '2095-12-01', 'end_date' => '2096-04-07'],
        ]], 'terms.1.start_date'],
        'duplicate term codes' => [['terms' => [
            ['id' => null, 'name' => 'Term 1', 'code' => 'T1', 'sequence' => 1, 'start_date' => '2095-09-06', 'end_date' => '2095-12-17'],
            ['id' => null, 'name' => 'Term 2', 'code' => 'T1', 'sequence' => 2, 'start_date' => '2096-01-10', 'end_date' => '2096-04-07'],
        ]], 'terms'],
        'no terms' => [['terms' => []], 'terms'],
    ]);

    it('rejects a year that overlaps another year of the same school but not of another school', function () {
        $existing = $this->fixture['brightYear'];
        $overlap = academicYearPayload([
            'start_date' => $existing->start_date->toDateString(),
            'end_date' => $existing->end_date->toDateString(),
            'terms' => [['id' => null, 'name' => 'Term 1', 'code' => 'T1', 'sequence' => 1, 'start_date' => $existing->start_date->toDateString(), 'end_date' => $existing->start_date->addDays(30)->toDateString()]],
        ]);

        $this->actingAs($this->manager)->post($this->url.'/academic-years', $overlap)->assertSessionHasErrors('start_date');
        $this->actingAs(schoolManager($this->royal))->post('http://royalacademy.platform.test/school/settings/academic-years', academicYearPayload())->assertSessionHasNoErrors();
    });

    it('rejects a duplicate year code within the school', function () {
        $this->actingAs($this->manager)->post($this->url.'/academic-years', academicYearPayload())->assertSessionHasNoErrors();
        $this->post($this->url.'/academic-years', academicYearPayload(['start_date' => '2097-09-01', 'end_date' => '2098-07-01', 'terms' => [
            ['id' => null, 'name' => 'Term 1', 'code' => 'T1', 'sequence' => 1, 'start_date' => '2097-09-01', 'end_date' => '2097-12-01'],
        ]]))->assertSessionHasErrors('code');
    });

    it('allows only one current year and one current term', function () {
        $this->actingAs($this->manager)->post($this->url.'/academic-years', academicYearPayload())->assertSessionHasNoErrors();
        $year = inSchool($this->bright, fn () => AcademicYear::query()->where('code', '2095-96')->sole());
        $terms = inSchool($this->bright, fn () => $year->terms()->orderBy('term_number')->get());

        // A term can only become current inside the current year.
        $this->post($this->url."/academic-terms/{$terms[0]->id}/activate")->assertSessionHasErrors();

        $this->post($this->url."/academic-years/{$year->id}/activate")->assertSessionHasNoErrors();
        $this->post($this->url."/academic-years/{$this->fixture['brightYear']->id}/activate")->assertSessionHasErrors('status');
        $this->post($this->url."/academic-terms/{$terms[0]->id}/activate")->assertSessionHasNoErrors();
        $this->post($this->url."/academic-terms/{$terms[1]->id}/activate")->assertSessionHasErrors();

        expect(inSchool($this->bright, fn () => AcademicYear::query()->active()->count()))->toBe(1)
            ->and(inSchool($this->bright, fn () => AcademicTerm::query()->where('status', 'active')->count()))->toBe(1)
            ->and(brightAudit('academic_year.activated'))->toBeTrue();

        // Closing the year closes its current term too.
        $this->post($this->url."/academic-years/{$year->id}/close")->assertSessionHasNoErrors();
        expect(inSchool($this->bright, fn () => AcademicTerm::query()->where('status', 'active')->count()))->toBe(0);
    });

    it('updates terms in place and keeps them within the school', function () {
        $this->actingAs($this->manager)->post($this->url.'/academic-years', academicYearPayload())->assertSessionHasNoErrors();
        $year = inSchool($this->bright, fn () => AcademicYear::query()->where('code', '2095-96')->with('terms')->sole());

        $payload = academicYearPayload(['name' => '2095/2096 (revised)']);
        foreach ($year->terms->sortBy('term_number')->values() as $i => $term) {
            $payload['terms'][$i]['id'] = $term->id;
        }
        // A term id of another school is ignored rather than moved.
        $payload['terms'][0]['id'] = $this->fixture['royalTerm']->id;

        $this->put($this->url."/academic-years/{$year->id}", $payload);

        expect($this->fixture['royalTerm']->fresh()->academic_year_id)->toBe($this->fixture['royalYear']->id)
            ->and($this->fixture['royalTerm']->fresh()->name)->toBe('Term 1');
    });

    it('hides another school\'s years and terms', function () {
        $royalYear = $this->fixture['royalYear'];

        $this->actingAs($this->manager)->get($this->url."/academic-years/{$royalYear->id}")->assertNotFound();
        $this->put($this->url."/academic-years/{$royalYear->id}", academicYearPayload())->assertNotFound();
        $this->post($this->url."/academic-years/{$royalYear->id}/close")->assertNotFound();
        $this->post($this->url."/academic-terms/{$this->fixture['royalTerm']->id}/close")->assertNotFound();

        expect($royalYear->fresh()->status->value)->toBe('planned');
    });
});

describe('grading systems', function () {
    it('creates the first system as the default and lets the school switch the default', function () {
        $this->actingAs($this->manager)->post($this->url.'/grading', gradingPayload())->assertSessionHasNoErrors();
        $this->post($this->url.'/grading', gradingPayload(['name' => 'Simple pass/fail', 'bands' => [
            ['code' => 'P', 'min_score' => '50', 'max_score' => '100', 'is_pass' => true],
            ['code' => 'F', 'min_score' => '0', 'max_score' => '49.99', 'is_pass' => false],
        ]]))->assertSessionHasNoErrors();

        $systems = inSchool($this->bright, fn () => GradingSystem::query()->orderBy('id')->get());
        expect($systems[0]->is_default)->toBeTrue()->and($systems[1]->is_default)->toBeFalse();

        $this->post($this->url."/grading/{$systems[1]->public_id}/default")->assertSessionHasNoErrors();
        expect($systems[0]->fresh()->is_default)->toBeFalse()->and($systems[1]->fresh()->is_default)->toBeTrue()
            ->and(brightAudit('grading.default_changed'))->toBeTrue();

        $this->get($this->url."/grading/{$systems[1]->public_id}")->assertInertia(fn (Assert $page) => $page->component('school/settings/grading/show')->has('system.bands', 2));
    });

    it('rejects overlapping ranges, inverted ranges and duplicate grades', function (array $bands, string $error) {
        $this->actingAs($this->manager)->post($this->url.'/grading', gradingPayload(['bands' => $bands]))->assertSessionHasErrors($error);
    })->with([
        'overlap' => [[['code' => 'A', 'min_score' => '70', 'max_score' => '100', 'is_pass' => true], ['code' => 'B', 'min_score' => '60', 'max_score' => '70', 'is_pass' => true]], 'bands.1.min_score'],
        'inverted' => [[['code' => 'A', 'min_score' => '90', 'max_score' => '80', 'is_pass' => true]], 'bands.0.min_score'],
        'duplicate code' => [[['code' => 'A', 'min_score' => '70', 'max_score' => '100', 'is_pass' => true], ['code' => 'A', 'min_score' => '0', 'max_score' => '69.99', 'is_pass' => false]], 'bands.1.code'],
        'out of range' => [[['code' => 'A', 'min_score' => '0', 'max_score' => '101', 'is_pass' => true]], 'bands.0.max_score'],
    ]);

    it('hides another school\'s grading systems', function () {
        $royalManager = schoolManager($this->royal);
        $this->actingAs($royalManager)->post('http://royalacademy.platform.test/school/settings/grading', gradingPayload())->assertSessionHasNoErrors();
        $royalSystem = inSchool($this->royal, fn () => GradingSystem::query()->sole());

        $this->actingAs($this->manager)->get($this->url."/grading/{$royalSystem->public_id}")->assertNotFound();
        $this->put($this->url."/grading/{$royalSystem->public_id}", gradingPayload(['name' => 'Hijacked']))->assertNotFound();

        expect($royalSystem->fresh()->name)->toBe('WAEC style');
    });

    it('creates no grading system automatically', function () {
        registeredSchool();

        expect(inPlatform(fn () => GradingSystem::withoutSchoolScope()->count()))->toBe(0);
    });
});

describe('attendance, finance and notification settings', function () {
    it('validates attendance times and statuses', function () {
        $this->actingAs($this->manager);
        $valid = ['tracking_enabled' => true, 'days' => ['mon', 'tue'], 'opening_time' => '07:30', 'closing_time' => '15:00', 'statuses' => ['present', 'absent', 'late'], 'notifications_enabled' => false];

        $this->put($this->url.'/attendance', [...$valid, 'closing_time' => '07:00'])->assertSessionHasErrors('closing_time');
        $this->put($this->url.'/attendance', [...$valid, 'statuses' => ['present', 'late']])->assertSessionHasErrors('statuses');
        $this->put($this->url.'/attendance', [...$valid, 'days' => ['funday']])->assertSessionHasErrors('days.0');
        $this->put($this->url.'/attendance', [...$valid, 'late_after_time' => '16:00'])->assertSessionHasErrors('late_after_time');
        $this->put($this->url.'/attendance', $valid)->assertSessionHasNoErrors();

        $this->get($this->url.'/attendance')->assertInertia(fn (Assert $page) => $page->where('configured', true)->where('values.days', ['mon', 'tue'])->where('values.opening_time', '07:30'));
        expect(brightAudit('school.settings.attendance_updated'))->toBeTrue()
            ->and(inSchool($this->royal, fn () => SchoolSetting::query()->where('category', 'attendance')->exists()))->toBeFalse();
    });

    it('keeps GHS as the default currency and saves school finance preferences only', function () {
        $this->actingAs($this->manager);
        $valid = ['currency' => 'GHS', 'payment_reference' => 'student_number', 'invoice_number_digits' => 5, 'receipt_show_logo' => true, 'invoice_prefix' => 'BFA'];

        $this->put($this->url.'/finance', [...$valid, 'currency' => 'cedis'])->assertSessionHasErrors('currency');
        $this->put($this->url.'/finance', [...$valid, 'invoice_prefix' => 'bad prefix'])->assertSessionHasErrors('invoice_prefix');
        $this->put($this->url.'/finance', $valid)->assertSessionHasNoErrors();

        expect($this->bright->fresh()->currency)->toBe('GHS')
            // School fee preferences never touch the SaaS subscription currency.
            ->and(config('subscriptions.currency'))->toBe('GHS');
    });

    it('stores SMS as a preference only and requires it to be switched on before choosing SMS', function () {
        $this->actingAs($this->manager);
        $valid = ['in_app_enabled' => true, 'email_enabled' => true, 'sms_enabled' => false, 'parent_channels' => ['in_app'], 'attendance_alerts_enabled' => false,
            'attendance_alert_channels' => [], 'announcements_enabled' => true, 'announcement_channels' => ['in_app'], 'contact_email' => null, 'contact_phone' => null];

        $this->put($this->url.'/notifications', [...$valid, 'parent_channels' => ['sms']])->assertSessionHasErrors('parent_channels');
        $this->put($this->url.'/notifications', [...$valid, 'sms_enabled' => true, 'parent_channels' => ['sms', 'in_app']])->assertSessionHasNoErrors();

        expect(DB::table('sms_wallet_transactions')->count())->toBe(0);
    });
});

describe('school address', function () {
    it('changes the subdomain, keeps the old one reserved and continues on the new host', function () {
        $this->actingAs($this->manager)->put($this->url.'/domain', ['subdomain' => 'admin'])->assertSessionHasErrors('subdomain');
        $this->put($this->url.'/domain', ['subdomain' => 'royalacademy'])->assertSessionHasErrors('subdomain');

        $this->put($this->url.'/domain', ['subdomain' => 'brightfuture-gh'], ['X-Inertia' => 'true'])->assertStatus(409)
            ->assertHeader('X-Inertia-Location', 'http://brightfuture-gh.platform.test/school/settings/domain');

        $domains = inPlatform(fn () => SchoolDomain::query()->where('school_id', $this->bright->id)->get()->keyBy('domain'));
        expect($domains['brightfuture-gh.platform.test']->is_primary)->toBeTrue()
            ->and($domains['brightfuture.platform.test']->is_primary)->toBeFalse()
            ->and($domains['brightfuture.platform.test']->is_active)->toBeFalse()
            ->and(brightAudit('school.domain.changed'))->toBeTrue();

        // The old address no longer opens the school, and nobody else can take it. Every real request gets a new
        // TenantResolver; this test reuses one application, so drop the one that remembered the old address.
        app()->forgetInstance(TenantResolver::class);
        $this->get('http://brightfuture.platform.test/')->assertNotFound();
        $this->get('http://brightfuture-gh.platform.test/')->assertOk();
        $this->getJson('http://platform.test/register/subdomain?q=brightfuture')->assertJsonPath('available', false);
    });
});
