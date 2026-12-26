<?php

namespace App\Http\Controllers\Portal;

use App\Http\Controllers\Controller;
use App\Services\Portal\PortalAccess;
use App\Services\Portal\TeacherWorkspace;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Phase 12. The teacher portal: the teacher's own profile, classes, class lists and timetable. Everything is read
 * through TeacherScope, so a class the teacher does not teach is "not found". Taking registers and entering marks stay
 * on the existing attendance and examination pages and services, which check the same scope again.
 */
class TeachingController extends Controller
{
    public function __construct(private readonly PortalAccess $access, private readonly TeacherWorkspace $teaching) {}

    public function classes(Request $request): Response
    {
        $user = $this->teacher($request);

        return Inertia::render('portal/teaching/classes', [
            'profile' => $this->teaching->profile($user),
            'classes' => $this->teaching->classes($user),
        ]);
    }

    public function show(Request $request, int $class): Response
    {
        $user = $this->teacher($request);
        $stream = $request->integer('stream') ?: null;

        return Inertia::render('portal/teaching/class', $this->teaching->classList($user, $class, $stream) + [
            'canTakeAttendance' => $user->can('attendance.record'),
        ]);
    }

    public function timetable(Request $request): Response
    {
        $user = $this->teacher($request);

        return Inertia::render('portal/teaching/timetable', ['timetable' => $this->teaching->timetable($user)]);
    }

    private function teacher(Request $request)
    {
        $user = $request->user();
        abort_unless($this->access->isTeacher($user), 404);

        return $user;
    }
}
