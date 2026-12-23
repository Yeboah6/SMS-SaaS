<?php

namespace App\Http\Controllers\Platform;

use App\Enums\SchoolRole;
use App\Exceptions\Access\InvitationException;
use App\Http\Controllers\Controller;
use App\Models\Platform\School;
use App\Services\Onboarding\SchoolOnboardingService;
use App\Services\Platform\SchoolRegistrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Platform help with a school's set-up. Platform staff never edit the school's configuration here: they can only
 * (re)send the administrator invitation through the normal invitation workflow, or email a reminder. Both are audited.
 */
class SchoolOnboardingController extends Controller
{
    public function invite(Request $request, School $school, SchoolRegistrationService $registration): RedirectResponse
    {
        Gate::authorize('assistOnboarding', $school);

        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:255'],
            'role' => ['required', Rule::in(array_map(fn (SchoolRole $r) => $r->value, SchoolRegistrationService::ADMINISTRATOR_ROLES))],
        ]);

        try {
            $registration->inviteAdministrator($request->user(), $school, $data['email'], SchoolRole::from($data['role']));
        } catch (InvitationException $e) {
            throw ValidationException::withMessages(['email' => $e->getMessage()]);
        }

        return back()->with('success', 'Invitation sent to '.strtolower($data['email']).'.');
    }

    public function remind(Request $request, School $school, SchoolOnboardingService $onboarding): RedirectResponse
    {
        $count = $onboarding->remind($request->user(), $school);

        return back()->with('success', "Reminder sent to {$count} administrator".($count === 1 ? '' : 's').'.');
    }
}
