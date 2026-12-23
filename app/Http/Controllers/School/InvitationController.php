<?php

namespace App\Http\Controllers\School;

use App\Exceptions\Access\InvitationException;
use App\Http\Controllers\Controller;
use App\Models\Access\SchoolInvitation;
use App\Services\Authorization\InvitationService;
use App\Services\Authorization\RoleManagementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class InvitationController extends Controller
{
    public function __construct(
        private readonly InvitationService $invitations,
        private readonly RoleManagementService $roles,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role_id' => ['required', 'integer'],
        ]);

        try {
            $this->invitations->create($request->user(), $data['email'], $this->roles->find($data['role_id']), $request->getSchemeAndHttpHost());
        } catch (InvitationException $e) {
            throw ValidationException::withMessages(['email' => $e->getMessage()]);
        }

        return back()->with('success', 'Invitation sent');
    }

    public function destroy(Request $request, SchoolInvitation $invitation): RedirectResponse
    {
        try {
            $this->invitations->revoke($request->user(), $invitation);
        } catch (InvitationException $e) {
            throw ValidationException::withMessages(['invitation' => $e->getMessage()]);
        }

        return back()->with('success', 'Invitation revoked');
    }
}
