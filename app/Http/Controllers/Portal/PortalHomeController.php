<?php

namespace App\Http\Controllers\Portal;

use App\Enums\AcademicStatus;
use App\Http\Controllers\Controller;
use App\Models\Academic\AcademicTerm;
use App\Models\People\Student;
use App\Services\Academic\CalendarFeed;
use App\Services\Attendance\AttendanceSummary;
use App\Services\Communication\AnnouncementInbox;
use App\Services\Communication\NotificationCenter;
use App\Services\Finance\StudentAccountService;
use App\Services\Portal\LearnerOverview;
use App\Services\Portal\PortalAccess;
use App\Services\Portal\TeacherWorkspace;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 12. The portal home: one page for every member with portal.access, showing the sections that apply to them in
 * this school (teaching, children, own record), plus their announcements, notifications and the coming dates.
 */
class PortalHomeController extends Controller
{
    public function __invoke(
        Request $request,
        PortalAccess $access,
        TeacherWorkspace $teaching,
        LearnerOverview $learner,
        AnnouncementInbox $inbox,
        NotificationCenter $notifications,
        CalendarFeed $calendar,
    ): Response {
        $user = $request->user();
        $student = $access->student($user);
        $termId = AcademicTerm::query()->where('status', AcademicStatus::Active->value)->value('id');

        return Inertia::render('portal/home', [
            'teacher' => $access->isTeacher($user) ? [
                'profile' => $teaching->profile($user),
                'classes' => $teaching->classes($user),
                'timetable' => $teaching->timetable($user),
                'attendance' => $teaching->attendanceTasks($user),
                'pendingMarks' => $teaching->pendingMarks($user),
                'examinations' => $teaching->upcomingExaminations($user),
            ] : null,
            'children' => $access->children($user)->map(fn (Student $child) => $this->childCard($child, $learner, $termId))->values()->all(),
            'student' => $student ? [
                'profile' => $learner->profile($student),
                'attendance' => app(AttendanceSummary::class)->student($student->getKey(), null, null, $termId),
                'examinations' => $learner->upcomingExaminations($student, 5),
            ] : null,
            'announcements' => $inbox->recent($user, 5),
            'notifications' => $notifications->recent($user, 5),
            'events' => $this->events($calendar),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function childCard(Student $child, LearnerOverview $learner, ?int $termId): array
    {
        $account = app(StudentAccountService::class)->summary($child);

        return [
            'profile' => $learner->profile($child),
            'attendance' => app(AttendanceSummary::class)->student($child->getKey(), null, null, $termId),
            'fees' => ['currency' => $account['currency'], 'balance' => $account['balance'], 'overdue' => $account['overdue'], 'openInvoices' => $account['openInvoices']],
            'examinations' => $learner->upcomingExaminations($child, 3),
        ];
    }

    /**
     * School calendar dates for the next 30 days, without staff links or event descriptions.
     *
     * @return array<int, array<string, mixed>>
     */
    private function events(CalendarFeed $calendar): array
    {
        return array_map(fn (array $item) => [
            'date' => $item['date'],
            'title' => $item['note'] ?? $item['title'],
            'kind' => $item['kind'],
            'label' => $item['eventTypeLabel'] ?? ucfirst($item['kind']),
            'closed' => (bool) ($item['closed'] ?? false),
            'startsOn' => $item['startsOn'],
            'endsOn' => $item['endsOn'],
        ], $calendar->upcoming(30, 6));
    }
}
