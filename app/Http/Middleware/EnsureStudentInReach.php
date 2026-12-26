<?php

namespace App\Http\Middleware;

use App\Models\People\Student;
use App\Services\Academic\StudentReach;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Phase 12. Student pages answer 404 for students outside the user's reach (StudentReach), the same as a record of
 * another school, so a teacher cannot open other classes' students by changing the URL.
 */
class EnsureStudentInReach
{
    public function __construct(private readonly StudentReach $reach) {}

    public function handle(Request $request, Closure $next): Response
    {
        $student = $request->route('student');

        if ($student instanceof Student && ! $this->reach->reaches($request->user(), $student)) {
            abort(404);
        }

        return $next($request);
    }
}
