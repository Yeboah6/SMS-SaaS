<?php

namespace App\Http\Controllers\School;

use App\Enums\Academic\AttendanceStatus;
use App\Enums\AcademicStatus;
use App\Enums\Onboarding\OnboardingStatus;
use App\Enums\Onboarding\OnboardingStep;
use App\Enums\People\RecordStatus;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Models\Academic\AcademicTerm;
use App\Models\Academic\AcademicYear;
use App\Models\Academic\SchoolClass;
use App\Models\Attendance\AttendanceSession;
use App\Models\Attendance\StudentAttendance;
use App\Models\Onboarding\SchoolOnboarding;
use App\Services\Academic\CalendarFeed;
use App\Services\Academic\TeacherScope;
use App\Services\Communication\AnnouncementInbox;
use App\Services\Onboarding\SchoolOnboardingService;
use App\Services\Portal\PortalAccess;
use App\Services\Portal\SchoolDashboardSummary;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The school dashboard. Until required set-up is done, people who can finish it are sent to the wizard; others see the
 * dashboard with a notice. Access itself is unchanged: membership, school status and permissions are checked by the
 * route middleware as before, and onboarding never grants or bypasses anything.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request, SchoolOnboardingService $onboarding, CalendarFeed $feed, SchoolDashboardSummary $summary, AnnouncementInbox $inbox): Response|RedirectResponse
    {
        // Phase 12: teachers, parents and students work in the portal. Anyone else without the dashboard is refused, as
        // the route's can:school.dashboard.view middleware did before.
        if (! $request->user()->can(Permission::SchoolDashboardView->value)) {
            abort_unless($request->user()->can(Permission::PortalAccess->value), 403);

            return redirect('/portal');
        }

        $record = $onboarding->current();
        $canSetUp = $request->user()->hasPermissionTo(Permission::SchoolSettingsManage->value);

        if ($record !== null && $record->status !== OnboardingStatus::Completed && $canSetUp) {
            return redirect('/school/onboarding');
        }

        // The page appears with the year, term and set-up notice. The counts and lists that need most of the queries
        // (today's attendance, coming dates, the summary, announcements) follow in one request that the browser makes once
        // the page is shown (Inertia deferred props). That request passes the same route, middleware and permission checks;
        // each closure runs only in the request that asks for its data.
        return Inertia::render('school/dashboard', [
            'setup' => fn () => $record === null ? null : [
                'completed' => $record->status === OnboardingStatus::Completed,
                'reminders' => $canSetUp ? $this->reminders($onboarding, $record) : [],
            ],
            'academic' => fn () => $this->academic($request),
            'financeFocused' => fn () => app(PortalAccess::class)->financeFocused($request->user()),
            'attendance' => Inertia::defer(fn () => $this->attendance($request)),
            'upcoming' => Inertia::defer(fn () => $request->user()->hasPermissionTo(Permission::CalendarView->value) ? $feed->upcoming(30, 6) : null),
            // Phase 12: people, classes, staff attendance, fees and recent activity, each behind its own permission.
            'summary' => Inertia::defer(fn () => $summary->build($request->user())),
            'announcements' => Inertia::defer(fn () => $inbox->recent($request->user(), 4)),
        ]);
    }

    /**
     * Optional set-up steps that were skipped, with where to configure them.
     *
     * @return array<int, array{label: string, href: string}>
     */
    private function reminders(SchoolOnboardingService $onboarding, SchoolOnboarding $record): array
    {
        $reminders = [];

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

        return $reminders;
    }

    /**
     * The current academic year and term, and what the member may do on the dashboard.
     *
     * @return array<string, mixed>
     */
    private function academic(Request $request): array
    {
        $user = $request->user();
        $today = CarbonImmutable::today();
        $year = AcademicYear::query()->where('status', AcademicStatus::Active->value)->first();
        $term = AcademicTerm::query()->where('status', AcademicStatus::Active->value)->first();

        return [
            'year' => $year ? ['name' => $year->name, 'startDate' => $year->start_date->toDateString(), 'endDate' => $year->end_date->toDateString()] : null,
            'term' => $term ? [
                'name' => $term->name,
                'startDate' => $term->start_date->toDateString(),
                'endDate' => $term->end_date->toDateString(),
                'daysLeft' => $term->end_date->isBefore($today) ? 0 : (int) $today->diffInDays($term->end_date),
            ] : null,
            'can' => [
                'manageYears' => $user->hasPermissionTo(Permission::SchoolSettingsManage->value),
                'viewAttendance' => $user->hasPermissionTo(Permission::AttendanceView->value),
                'takeAttendance' => $user->hasPermissionTo(Permission::AttendanceRecord->value),
                'calendar' => $user->hasPermissionTo(Permission::CalendarView->value),
            ],
        ];
    }

    /**
     * Today's registers from the school's own records: the classes the member reaches, registers taken and marks.
     *
     * @return array{classes: int, registers: int, marked: int, present: int, absent: int}|null
     */
    private function attendance(Request $request): ?array
    {
        $user = $request->user();

        if (! $user->hasPermissionTo(Permission::AttendanceView->value)) {
            return null;
        }

        $scope = TeacherScope::for($user);
        $classIds = $scope->classIds();
        $classes = SchoolClass::query()->where('status', RecordStatus::Active->value)->when($classIds !== null, fn ($q) => $q->whereIn('id', $classIds ?: [0]))->count();
        $sessions = $scope->restrictStreams(AttendanceSession::query()->where('session_date', CarbonImmutable::today()->toDateString()));
        $marks = StudentAttendance::query()->whereIn('attendance_session_id', (clone $sessions)->select('id'))
            ->groupBy('status')->pluck(DB::raw('COUNT(*)'), 'status');

        return [
            'classes' => $classes,
            'registers' => (clone $sessions)->distinct()->count('school_class_id'),
            'marked' => (int) $marks->sum(),
            'present' => (int) (($marks[AttendanceStatus::Present->value] ?? 0) + ($marks[AttendanceStatus::Late->value] ?? 0)),
            'absent' => (int) ($marks[AttendanceStatus::Absent->value] ?? 0),
        ];
    }
}
