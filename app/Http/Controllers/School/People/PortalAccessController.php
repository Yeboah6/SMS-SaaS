<?php

namespace App\Http\Controllers\School\People;

use App\Exceptions\Access\InvitationException;
use App\Http\Controllers\Controller;
use App\Models\People\Guardian;
use App\Models\People\Student;
use App\Services\Authorization\InvitationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Phase 12. Giving guardians and students portal accounts, from their record pages. The invitation goes to the email
 * address on the record; the account is linked to the record only when the person accepts it (InvitationService).
 */
class PortalAccessController extends Controller
{
    public function __construct(private readonly InvitationService $invitations) {}

    public function inviteGuardian(Request $request, Guardian $guardian): RedirectResponse
    {
        return $this->invite($request, $guardian);
    }

    public function unlinkGuardian(Request $request, Guardian $guardian): RedirectResponse
    {
        return $this->unlink($request, $guardian);
    }

    public function inviteStudent(Request $request, Student $student): RedirectResponse
    {
        return $this->invite($request, $student);
    }

    public function unlinkStudent(Request $request, Student $student): RedirectResponse
    {
        return $this->unlink($request, $student);
    }

    private function invite(Request $request, Guardian|Student $record): RedirectResponse
    {
        try {
            [$invitation] = $this->invitations->invitePortal($request->user(), $record, $request->getSchemeAndHttpHost());
        } catch (InvitationException $e) {
            throw ValidationException::withMessages(['portal' => $e->getMessage()]);
        }

        return back()->with('success', "Portal invitation sent to {$invitation->email}. Access starts when it is accepted.");
    }

    private function unlink(Request $request, Guardian|Student $record): RedirectResponse
    {
        try {
            $this->invitations->unlinkPortal($request->user(), $record);
        } catch (InvitationException $e) {
            throw ValidationException::withMessages(['portal' => $e->getMessage()]);
        }

        return back()->with('success', 'Portal access removed.');
    }
}
