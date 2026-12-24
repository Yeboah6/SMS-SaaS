<?php

namespace App\Http\Controllers\School\Settings;

use App\Enums\Onboarding\OnboardingStatus;
use App\Enums\Onboarding\OnboardingStep;
use App\Http\Controllers\Controller;
use App\Http\Controllers\School\Concerns\PresentsSchoolConfiguration;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\GradingSystem;
use App\Models\Platform\SchoolSetting;
use App\Services\Configuration\SchoolConfigurationService;
use App\Services\Onboarding\SchoolDomainService;
use App\Services\Onboarding\SchoolOnboardingService;
use App\Services\People\PeopleSettings;
use App\Services\Tenancy\SchoolContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** School-wide settings of the current school (school.settings.manage, enforced by the route and the services). */
class SettingsController extends Controller
{
    use PresentsSchoolConfiguration;

    public function __construct(
        private readonly SchoolConfigurationService $configuration,
        private readonly SchoolContext $context,
    ) {}

    public function index(SchoolOnboardingService $onboarding): Response
    {
        $school = $this->context->schoolOrFail();
        $record = $onboarding->current();
        $profile = $this->configuration->profile($school);
        $current = AcademicYear::query()->active()->first();

        return Inertia::render('school/settings/index', [
            'onboarding' => $record === null ? null : [
                'status' => $record->status->value,
                'progress' => $record->progress(),
                'completed' => $record->status === OnboardingStatus::Completed,
            ],
            'sections' => [
                'profile' => ['configured' => $onboarding->unmet(OnboardingStep::School) === null, 'summary' => $school->name],
                'branding' => ['configured' => $profile['logo_url'] !== null || $profile['primary_color'] !== null, 'summary' => $profile['logo_url'] ? 'Logo uploaded' : null],
                'domain' => ['configured' => true, 'summary' => $this->domainSummary($school)['host']],
                'academic' => ['configured' => AcademicYear::query()->exists(), 'summary' => $current ? "Current year: {$current->name}" : null],
                'grading' => ['configured' => GradingSystem::query()->exists(), 'summary' => GradingSystem::query()->where('is_default', true)->value('name')],
                'attendance' => ['configured' => $this->configuration->isConfigured('attendance'), 'summary' => null],
                'academics' => ['configured' => $this->configuration->isConfigured('academics'), 'summary' => null],
                'finance' => ['configured' => $this->configuration->isConfigured('finance'), 'summary' => $school->currency],
                'notifications' => ['configured' => $this->configuration->isConfigured('notifications'), 'summary' => null],
                'people' => ['configured' => SchoolSetting::query()->where('category', PeopleSettings::CATEGORY)->exists(), 'summary' => null],
            ],
        ]);
    }

    public function profile(): Response
    {
        return Inertia::render('school/settings/profile', [
            'information' => $this->configuration->information($this->context->schoolOrFail()),
            'options' => SchoolConfigurationService::options(),
        ]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $request->merge(['country' => strtoupper(trim((string) $request->input('country')))]);
        $this->configuration->updateInformation($request->user(), $request->validate(SchoolConfigurationService::informationRules()));

        return back()->with('success', 'School profile saved.');
    }

    public function branding(): Response
    {
        return Inertia::render('school/settings/branding', ['profile' => $this->configuration->profile($this->context->schoolOrFail())]);
    }

    public function updateBranding(Request $request): RedirectResponse
    {
        $this->configuration->updateProfile($request->user(), $request->validate(SchoolConfigurationService::profileRules()));

        return back()->with('success', 'Profile and branding saved.');
    }

    public function uploadLogo(Request $request): RedirectResponse
    {
        $this->configuration->uploadLogo($request->user(), $request->validate(SchoolConfigurationService::logoRules())['logo']);

        return back()->with('success', 'Logo updated.');
    }

    public function removeLogo(Request $request): RedirectResponse
    {
        $this->configuration->removeLogo($request->user());

        return back()->with('success', 'Logo removed.');
    }

    public function domain(): Response
    {
        return Inertia::render('school/settings/domain', ['domain' => $this->domainSummary($this->context->schoolOrFail())]);
    }

    public function updateDomain(Request $request, SchoolDomainService $domains): RedirectResponse|HttpResponse
    {
        $label = $request->validate(['subdomain' => ['required', 'string', 'max:63']])['subdomain'];
        $domain = $domains->change($request->user(), $label);

        if ($domain->domain !== $request->getHost()) {
            return Inertia::location($domains->url($domain->domain, '/school/settings/domain'));
        }

        return back()->with('success', 'The school address is unchanged.');
    }

    public function preferences(string $category): Response
    {
        return Inertia::render('school/settings/preferences', [
            'category' => $category,
            ...$this->configuration->settings($category),
            'options' => SchoolConfigurationService::options(),
        ]);
    }

    public function updatePreferences(Request $request, string $category): RedirectResponse
    {
        $this->configuration->updateSettings($request->user(), $category, $request->all());

        return back()->with('success', 'Settings saved.');
    }
}
