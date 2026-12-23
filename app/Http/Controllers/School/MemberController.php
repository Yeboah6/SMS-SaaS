<?php

namespace App\Http\Controllers\School;

use App\Http\Controllers\Controller;
use App\Models\Access\SchoolMembership;
use App\Services\Authorization\RoleManagementService;
use App\Services\Authorization\SchoolMembershipService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class MemberController extends Controller
{
    public function __construct(
        private readonly SchoolMembershipService $memberships,
        private readonly RoleManagementService $roles,
    ) {}

    public function assignRole(Request $request, SchoolMembership $membership): RedirectResponse
    {
        $data = $request->validate(['role_id' => ['required', 'integer']]);
        $this->roles->assign($request->user(), $membership->user, $this->roles->find($data['role_id']));

        return back()->with('success', 'Role assigned');
    }

    public function removeRole(Request $request, SchoolMembership $membership, string $role): RedirectResponse
    {
        $this->roles->remove($request->user(), $membership->user, $this->roles->find($role));

        return back()->with('success', 'Role removed');
    }

    public function suspend(Request $request, SchoolMembership $membership): RedirectResponse
    {
        $this->memberships->suspend($membership, $request->user(), $request->input('reason'));

        return back()->with('success', 'Member suspended');
    }

    public function reinstate(Request $request, SchoolMembership $membership): RedirectResponse
    {
        $this->memberships->reinstate($membership, $request->user());

        return back()->with('success', 'Member reinstated');
    }

    public function revoke(Request $request, SchoolMembership $membership): RedirectResponse
    {
        $this->memberships->revoke($membership, $request->user(), $request->input('reason'));

        return back()->with('success', 'Membership revoked');
    }
}
