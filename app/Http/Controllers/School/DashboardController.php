<?php

namespace App\Http\Controllers\School;

use App\Enums\Onboarding\OnboardingStatus;
use App\Enums\Onboarding\OnboardingStep;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Services\Onboarding\SchoolOnboardingService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The school dashboard. Until required set-up is done, people who can finish it are sent to the wizard; others see the
 * dashboard with a notice. Access itself is unchanged: membership, school status and permissions are checked by the
 * route middleware as before, and onboarding never grants or bypasses anything.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, SchoolOnboardingService $onboarding): Response|RedirectResponse
    {
        $record = $onboarding->current();
        $canSetUp = $request->user()->hasPermissionTo(Permission::SchoolSettingsManage->value);

        if ($record !== null && $record->status !== OnboardingStatus::Completed && $canSetUp) {
            return redirect('/school/onboarding');
        }

        $reminders = [];

        if ($record !== null && $canSetUp) {
            foreach ([OnboardingStep::Profile, OnboardingStep::Grading, OnboardingStep::Attendance, OnboardingStep::Finance, OnboardingStep::Notifications] as $step) {
                if ($onboarding->unmet($step) !== null || ($step === OnboardingStep::Profile && ! $record->isCompleted($step))) {
                    $reminders[] = ['label' => $step->label(), 'href' => match ($step) {
                        OnboardingStep::Profile => '/school/settings/branding',
                        OnboardingStep::Grading => '/school/settings/grading',
                        OnboardingStep::Attendance => '/school/settings/attendance',
                        OnboardingStep::Finance => '/school/settings/finance',
                        default => '/school/settings/notifications',
                    }];
                }
            }
        }

        return Inertia::render('school/dashboard', [
            'setup' => $record === null ? null : [
                'completed' => $record->status === OnboardingStatus::Completed,
                'reminders' => $reminders,
            ],
        ]);
    }
}
